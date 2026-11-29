<?php

namespace App\DTOs\Payroll;

class PayslipZipExportDto
{
    public function __construct(
        public readonly string $path,
        public readonly string $filename,
    ) {}
}
