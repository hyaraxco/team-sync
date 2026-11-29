<?php

namespace App\Services\Payroll;

use App\DTOs\Payroll\PayslipZipExportDto;
use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Services\PayslipPdfService;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

class PayslipZipExportService
{
    public function __construct(private readonly PayslipPdfService $payslipPdfService) {}

    /**
     * Build a ZIP of payslip PDFs in the export directory.
     *
     * Each payslip is rendered once, written to a per-export temp file, and added
     * without retaining all PDF strings in memory. Temp files are removed after
     * the ZIP closes; on failure the partial ZIP is removed and temps cleaned.
     *
     * Returns false when the ZIP cannot be created; throws on render/temp/add/close failure.
     */
    public function buildPayslipZip(Payroll $payroll, string $exportDirectory): PayslipZipExportDto|false
    {
        $month = $payroll->salary_month->format('F_Y');
        $zipPath = $exportDirectory.'/'.Str::uuid().'.zip';
        $filename = "Payroll_Payslips_{$month}.zip";
        $tempDir = dirname($zipPath).'/'.Str::uuid().'-tmp';
        $tempFiles = [];
        $zip = null;
        $completed = false;

        try {
            $zip = $this->createZip();

            $this->ensureDirectory(dirname($zipPath));
            $this->ensureDirectory($tempDir);

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return false;
            }

            foreach ($payroll->payrollDetails as $detail) {
                $pdf = $this->payslipPdfService->render($detail);
                $tempPath = $tempDir.'/'.Str::uuid().'.pdf';
                $tempFiles[] = $tempPath;
                $this->writeTempFile($tempPath, $pdf);
                unset($pdf);

                // libzip reads the temp file at close(), so keep it until the ZIP is closed.
                if (! $zip->addFile($tempPath, $this->payslipFilename($detail, $month))) {
                    throw new RuntimeException('Unable to add payslip to payroll PDF archive.');
                }
            }

            // close() flushes added entries; only then are temp files safe to remove.
            if (! $zip->close()) {
                throw new RuntimeException('Unable to finalize payroll PDF archive.');
            }

            $completed = true;

            return new PayslipZipExportDto($zipPath, $filename);
        } finally {
            if (! $completed) {
                if ($zip !== null) {
                    try {
                        $zip->close();
                    } catch (\Throwable) {
                        // ignore; partial archive is removed below
                    }
                }

                $this->discardArchive($zipPath);
            }

            foreach ($tempFiles as $tempFile) {
                if (is_file($tempFile)) {
                    @unlink($tempFile);
                }
            }

            if (is_dir($tempDir)) {
                @rmdir($tempDir);
            }
        }
    }

    public function discardArchive(string $zipPath): void
    {
        if (is_file($zipPath)) {
            @unlink($zipPath);
        }
    }

    protected function createZip(): ZipArchive
    {
        return new ZipArchive;
    }

    protected function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! $this->createDirectory($directory) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create payroll PDF export directory.');
        }
    }

    protected function createDirectory(string $directory): bool
    {
        try {
            return @mkdir($directory, 0755, true);
        } catch (\ErrorException) {
            return false;
        }
    }

    protected function writeFile(string $path, string $pdf): int|false
    {
        return file_put_contents($path, $pdf);
    }

    protected function writeTempFile(string $path, string $pdf): void
    {
        if ($this->writeFile($path, $pdf) !== strlen($pdf)) {
            throw new RuntimeException('Unable to write temporary payslip PDF.');
        }
    }

    private function payslipFilename(PayrollDetail $detail, string $month): string
    {
        $staffMember = $detail->staffMember;
        $employeeCode = $staffMember?->code ?: 'staff-'.$detail->staff_member_id;
        $employeeName = $staffMember?->user?->name ?: $staffMember?->full_name ?: 'employee';
        $safeName = Str::of($employeeName)->ascii()->slug('_')->limit(60, '');

        return sprintf(
            '%s_%s_%s_payslip_%s.pdf',
            $month,
            Str::slug((string) $employeeCode, '_'),
            $safeName !== '' ? $safeName : 'employee',
            $detail->id
        );
    }
}
