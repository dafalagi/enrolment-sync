<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use App\Database;
use App\Domain\Action;
use App\Domain\RowValidator;
use App\Import\CsvReader;
use App\Import\ImportService;
use App\Persistence\EnrolmentRepository;
use App\Persistence\SchemaManager;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Factory\AppFactory;
use Slim\Psr7\Stream;

$app = AppFactory::create();
$app->addBodyParsingMiddleware();

// CORS middleware so the Vite dev server (localhost:5173) can call the API (localhost:8000)
$app->add(function (Request $request, RequestHandler $handler): Response {
    if ($request->getMethod() === 'OPTIONS') {
        $response = new \Slim\Psr7\Response(204);
    } else {
        $response = $handler->handle($request);
    }

    return $response
        ->withHeader('Access-Control-Allow-Origin', '*')
        ->withHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
        ->withHeader('Access-Control-Allow-Headers', 'Content-Type');
});

$storageDir = __DIR__ . '/../storage/uploads';
if (!is_dir($storageDir)) {
    mkdir($storageDir, 0775, true);
}

$createService = static function (): ImportService {
    $pdo = Database::connect();
    (new SchemaManager($pdo))->createSchema();

    return new ImportService(
        new CsvReader(),
        new RowValidator(),
        new EnrolmentRepository($pdo),
    );
};

$jsonResponse = static function (Response $response, array $payload, int $status = 200): Response {
    $response->getBody()->write(json_encode($payload, JSON_THROW_ON_ERROR));
    return $response
        ->withStatus($status)
        ->withHeader('Content-Type', 'application/json');
};

$resolveUploadPath = static function (string $uploadId) use ($storageDir): ?string {
    if (preg_match('/^[a-f0-9]{32}$/', $uploadId) !== 1) {
        return null;
    }
    $path = $storageDir . '/' . $uploadId . '.csv';
    return is_file($path) ? $path : null;
};

$buildPreview = static function (
    ImportService $service,
    string $filePath,
    string $uploadId,
    ?string $actionFilter,
    int $limit = 500
): array {
    $counts = [
        'total' => 0,
        'create' => 0,
        'update' => 0,
        'unchanged' => 0,
        'skip' => 0,
        'conflict' => 0,
    ];
    $matchingCount = 0;
    $rows = [];

    foreach ($service->process($filePath, true) as $outcome) {
        $action = $outcome->action->value;
        $counts['total']++;
        $counts[$action]++;

        if ($actionFilter !== null && $actionFilter !== 'all' && $action !== $actionFilter) {
            continue;
        }

        $matchingCount++;
        if (count($rows) < $limit) {
            $norm = $outcome->normalizedRow;
            $raw = $outcome->rawRow;
            $rows[] = [
                'line' => $outcome->line,
                'action' => $action,
                'reason' => $outcome->reason->value,
                'email' => $norm?->email ?? ($raw['email'] ?? ''),
                'first_name' => $norm?->firstName ?? ($raw['first_name'] ?? ''),
                'last_name' => $norm?->lastName ?? ($raw['last_name'] ?? ''),
                'course_code' => $norm?->courseCode ?? ($raw['course_code'] ?? ''),
                'role' => $norm?->role ?? ($raw['role'] ?? ''),
                'starts_at' => $norm?->startsAtUtc?->format('Y-m-d H:i:s') ?? ($raw['starts_at'] ?? ''),
                'ends_at' => $norm?->endsAtUtc?->format('Y-m-d H:i:s') ?? ($raw['ends_at'] ?? ''),
                'status' => $norm?->status ?? ($raw['status'] ?? ''),
            ];
        }
    }

    return [
        'upload_id' => $uploadId,
        'summary' => $counts,
        'matching_count' => $matchingCount,
        'truncated' => $matchingCount > count($rows),
        'rows' => $rows,
    ];
};

// 1. Upload CSV & return diff preview
$app->post('/api/preview', function (Request $request, Response $response) use (
    $storageDir,
    $createService,
    $buildPreview,
    $jsonResponse
): Response {
    $files = $request->getUploadedFiles();
    $uploaded = $files['file'] ?? null;

    if ($uploaded === null || $uploaded->getError() !== UPLOAD_ERR_OK) {
        return $jsonResponse($response, ['error' => 'Please upload a valid CSV file.'], 400);
    }

    $uploadId = bin2hex(random_bytes(16));
    $targetPath = $storageDir . '/' . $uploadId . '.csv';
    $uploaded->moveTo($targetPath);

    $service = $createService();
    $payload = $buildPreview($service, $targetPath, $uploadId, null);

    return $jsonResponse($response, $payload);
});

// 2. Filter existing preview by action
$app->get('/api/preview/{id}', function (Request $request, Response $response, array $args) use (
    $resolveUploadPath,
    $createService,
    $buildPreview,
    $jsonResponse
): Response {
    $path = $resolveUploadPath((string) ($args['id'] ?? ''));
    if ($path === null) {
        return $jsonResponse($response, ['error' => 'Upload session not found.'], 404);
    }

    $queryParams = $request->getQueryParams();
    $action = isset($queryParams['action']) ? strtolower((string) $queryParams['action']) : null;

    $service = $createService();
    $payload = $buildPreview($service, $path, (string) $args['id'], $action);

    return $jsonResponse($response, $payload);
});

// 3. Apply uploaded CSV to PostgreSQL
$app->post('/api/apply', function (Request $request, Response $response) use (
    $resolveUploadPath,
    $createService,
    $jsonResponse
): Response {
    $body = (array) ($request->getParsedBody() ?? []);
    $uploadId = (string) ($body['upload_id'] ?? '');
    $path = $resolveUploadPath($uploadId);

    if ($path === null) {
        return $jsonResponse($response, ['error' => 'Upload session not found.'], 404);
    }

    $counts = [
        'total' => 0,
        'create' => 0,
        'update' => 0,
        'unchanged' => 0,
        'skip' => 0,
        'conflict' => 0,
    ];

    $service = $createService();
    foreach ($service->process($path, false) as $outcome) {
        $counts['total']++;
        $counts[$outcome->action->value]++;
    }

    return $jsonResponse($response, [
        'upload_id' => $uploadId,
        'applied' => true,
        'summary' => $counts,
    ]);
});

// 4. Download rejects.csv (skip + conflict rows)
$app->get('/api/rejects/{id}', function (Request $request, Response $response, array $args) use (
    $resolveUploadPath,
    $createService,
    $jsonResponse
): Response {
    $path = $resolveUploadPath((string) ($args['id'] ?? ''));
    if ($path === null) {
        return $jsonResponse($response, ['error' => 'Upload session not found.'], 404);
    }

    $tempStream = fopen('php://temp', 'r+b');
    if ($tempStream === false) {
        return $jsonResponse($response, ['error' => 'Failed to open output stream.'], 500);
    }

    $headers = [...CsvReader::EXPECTED_HEADERS, 'line', 'action', 'reason'];
    fputcsv($tempStream, $headers, ',', '"', '\\');

    $service = $createService();
    foreach ($service->process($path, true) as $outcome) {
        if ($outcome->action !== Action::Skip && $outcome->action !== Action::Conflict) {
            continue;
        }

        $csvRow = [];
        foreach (CsvReader::EXPECTED_HEADERS as $col) {
            $csvRow[] = $outcome->rawRow[$col] ?? '';
        }
        $csvRow[] = (string) $outcome->line;
        $csvRow[] = $outcome->action->value;
        $csvRow[] = $outcome->reason->value;

        fputcsv($tempStream, $csvRow, ',', '"', '\\');
    }

    rewind($tempStream);

    return $response
        ->withHeader('Content-Type', 'text/csv; charset=utf-8')
        ->withHeader('Content-Disposition', 'attachment; filename="rejects.csv"')
        ->withBody(new Stream($tempStream));
});

$app->run();