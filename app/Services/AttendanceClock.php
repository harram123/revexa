<?php
namespace App\Services;

use DateTimeImmutable;

interface AttendanceClock
{
    public function now(): DateTimeImmutable;
    public function source(): string;
}
