<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class AssignmentConflictException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Konsultasi sudah diterima paralegal lain atau statusnya tidak lagi tersedia.');
    }
}
