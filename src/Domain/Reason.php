<?php

declare(strict_types=1);

namespace App\Domain;

enum Reason: string
{
    case Ok = 'ok';
    case MissingField = 'missing_field';
    case InvalidEmail = 'invalid_email';
    case InvalidRole = 'invalid_role';
    case InvalidStatus = 'invalid_status';
    case BadDate = 'bad_date';
    case EndsBeforeStart = 'ends_before_start';
    case DuplicateInFile = 'duplicate_in_file';
    case StaleSource = 'stale_source';
    case RoleConflictInFile = 'role_conflict_in_file';
}