<?php

namespace Tests\Unit\Services\Payroll;

use App\Models\Payroll;
use App\Models\PayrollDetail;
use App\Services\Payroll\PayslipZipExportService;
use App\Services\PayslipPdfService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;
use ZipArchive;

class PayslipZipExportServiceTest extends TestCase
{
    private string $outputDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputDir = sys_get_temp_dir().'/payslip-zip-test-'.Str::uuid();
        mkdir($this->outputDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->outputDir)) {
            foreach (glob($this->outputDir.'/*') ?: [] as $entry) {
                if (is_dir($entry)) {
                    foreach (glob($entry.'/*') ?: [] as $inner) {
                        @unlink($inner);
                    }
                    @rmdir($entry);
                } else {
                    @unlink($entry);
                }
            }
            @rmdir($this->outputDir);
        }

        parent::tearDown();
    }

    public function test_builds_zip_with_all_payslips_and_no_temporary_leftovers(): void
    {
        $pdfService = Mockery::mock(PayslipPdfService::class);
        $pdfService->shouldReceive('render')->andReturnUsing(fn (PayrollDetail $d) => '%PDF-1.4 synthetic-'.$d->id);

        $service = new PayslipZipExportService($pdfService);
        $payroll = $this->payrollWithDetails(2);

        $result = $service->buildPayslipZip($payroll, $this->outputDir);

        $this->assertSame('Payroll_Payslips_April_2026.zip', $result->filename);
        $this->assertTrue(is_file($result->path));

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result->path));
        $this->assertSame(2, $zip->numFiles);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $this->assertStringEndsWith('.pdf', $name);
            $this->assertStringStartsWith('%PDF', (string) $zip->getFromIndex($i));
            $this->assertStringContainsString('April_2026', $name);
        }

        $zip->close();

        $this->assertSame([], glob($this->outputDir.'/*-tmp') ?: []);
        $this->assertSame([], glob($this->outputDir.'/*.pdf') ?: []);
    }

    public function test_cleans_up_temporary_files_and_partial_zip_on_render_failure(): void
    {
        $pdfService = Mockery::mock(PayslipPdfService::class);
        $pdfService->shouldReceive('render')->andReturn('%PDF-1.4 synthetic')->once();
        $pdfService->shouldReceive('render')->andThrow(new \RuntimeException('render failed'))->once();

        $service = new PayslipZipExportService($pdfService);
        $payroll = $this->payrollWithDetails(2);

        try {
            $service->buildPayslipZip($payroll, $this->outputDir);
            $this->fail('Expected render failure to bubble up.');
        } catch (\RuntimeException $e) {
            $this->assertSame('render failed', $e->getMessage());
        }

        $this->assertNoLeftovers();
    }

    public function test_cleans_up_partial_temp_file_after_short_write(): void
    {
        $pdfService = Mockery::mock(PayslipPdfService::class);
        $pdf = '%PDF-1.4 synthetic';
        $pdfService->shouldReceive('render')->andReturn($pdf);

        $service = Mockery::mock(PayslipZipExportService::class, [$pdfService])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('writeFile')->andReturnUsing(function (string $path, string $contents) {
            file_put_contents($path, substr($contents, 0, -1));

            return strlen($contents) - 1;
        });

        try {
            $service->buildPayslipZip($this->payrollWithDetails(1), $this->outputDir);
            $this->fail('Expected short write to bubble up.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to write temporary payslip PDF.', $e->getMessage());
        }

        $this->assertNoLeftovers();
    }

    public function test_continues_when_directory_creation_loses_a_race(): void
    {
        $pdfService = Mockery::mock(PayslipPdfService::class);
        $pdfService->shouldReceive('render')->andReturn('%PDF-1.4 synthetic');

        $service = Mockery::mock(PayslipZipExportService::class, [$pdfService])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('createDirectory')->twice()->andReturnUsing(function (string $directory) {
            mkdir($directory, 0755, true);

            return false;
        });

        $result = $service->buildPayslipZip($this->payrollWithDetails(1), $this->outputDir.'/shared');

        $this->assertTrue(is_file($result->path));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($result->path));
        $this->assertSame(1, $zip->numFiles);
        $zip->close();
        unlink($result->path);
        $this->assertSame([], glob($this->outputDir.'/shared/*-tmp') ?: []);
        $this->assertSame([], glob($this->outputDir.'/shared/*.pdf') ?: []);
        $this->assertSame([], array_values(array_diff(scandir($this->outputDir.'/shared'), ['.', '..'])));
    }

    public function test_directory_creation_warning_does_not_escape_as_exception(): void
    {
        $service = new class(Mockery::mock(PayslipPdfService::class)) extends PayslipZipExportService
        {
            public function tryCreateDirectory(string $directory): bool
            {
                return $this->createDirectory($directory);
            }
        };

        set_error_handler(function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        try {
            $this->assertFalse($service->tryCreateDirectory($this->outputDir));
        } finally {
            restore_error_handler();
        }
    }

    public function test_fails_when_directory_creation_does_not_succeed(): void
    {
        $pdfService = Mockery::mock(PayslipPdfService::class);
        $pdfService->shouldNotReceive('render');
        $service = Mockery::mock(PayslipZipExportService::class, [$pdfService])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('createDirectory')->once()->andReturn(false);

        try {
            $service->buildPayslipZip($this->payrollWithDetails(1), $this->outputDir.'/unavailable');
            $this->fail('Expected directory creation failure to bubble up.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to create payroll PDF export directory.', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($this->outputDir.'/unavailable');
        $this->assertNoLeftovers();
    }

    public function test_cleans_up_temporary_files_and_partial_zip_on_write_failure(): void
    {
        $pdfService = Mockery::mock(PayslipPdfService::class);
        $pdfService->shouldReceive('render')->andReturn('%PDF-1.4 synthetic');

        $service = Mockery::mock(PayslipZipExportService::class, [$pdfService])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('writeTempFile')->andThrow(new \RuntimeException('write failed'));

        try {
            $service->buildPayslipZip($this->payrollWithDetails(1), $this->outputDir);
            $this->fail('Expected write failure to bubble up.');
        } catch (\RuntimeException $e) {
            $this->assertSame('write failed', $e->getMessage());
        }

        $this->assertNoLeftovers();
    }

    public function test_cleans_up_temporary_files_and_partial_zip_on_add_failure(): void
    {
        $service = $this->partialServiceWithZipMock(addFile: false);

        try {
            $service->buildPayslipZip($this->payrollWithDetails(1), $this->outputDir);
            $this->fail('Expected add failure to bubble up.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to add payslip to payroll PDF archive.', $e->getMessage());
        }

        $this->assertNoLeftovers();
    }

    public function test_cleans_up_temporary_files_and_partial_zip_on_close_failure(): void
    {
        $service = $this->partialServiceWithZipMock(addFile: true, close: false);

        try {
            $service->buildPayslipZip($this->payrollWithDetails(1), $this->outputDir);
            $this->fail('Expected close failure to bubble up.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Unable to finalize payroll PDF archive.', $e->getMessage());
        }

        $this->assertNoLeftovers();
    }

    private function partialServiceWithZipMock(bool $addFile, bool $close = true): PayslipZipExportService
    {
        $pdfService = Mockery::mock(PayslipPdfService::class);
        $pdfService->shouldReceive('render')->andReturn('%PDF-1.4 synthetic');

        $zip = Mockery::mock(ZipArchive::class);
        $zip->shouldReceive('open')->andReturn(true);
        $zip->shouldReceive('addFile')->andReturn($addFile);
        $zip->shouldReceive('close')->andReturn($close);

        $service = Mockery::mock(PayslipZipExportService::class, [$pdfService])
            ->makePartial()
            ->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('createZip')->andReturn($zip);

        return $service;
    }

    private function payrollWithDetails(int $count): Payroll
    {
        $payroll = new Payroll;
        $payroll->salary_month = '2026-04-01';

        $details = [];
        for ($i = 1; $i <= $count; $i++) {
            $detail = new PayrollDetail;
            $detail->id = $i;
            $detail->staff_member_id = $i;
            $detail->setRelation('staffMember', null);
            $details[] = $detail;
        }

        $payroll->setRelation('payrollDetails', new EloquentCollection($details));

        return $payroll;
    }

    private function assertNoLeftovers(): void
    {
        $this->assertSame([], glob($this->outputDir.'/*.zip') ?: []);
        $this->assertSame([], glob($this->outputDir.'/*-tmp') ?: []);
        $this->assertSame([], glob($this->outputDir.'/*.pdf') ?: []);
        $this->assertSame([], array_values(array_diff(scandir($this->outputDir), ['.', '..'])));
    }
}
