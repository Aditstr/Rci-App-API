<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

class MembershipRequiredException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Konsultasi hanya tersedia untuk member dengan membership aktif.');
    }
}
