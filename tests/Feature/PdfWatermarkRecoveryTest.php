<?php

use App\Models\ResearchFile;
use App\Services\PdfWatermarkService;
use App\Services\PdfWatermarkTemporaryFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Smalot\PdfParser\Parser;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

beforeEach(function () {
    $this->disk = 'watermark-test-'.str()->uuid();
    $this->files = Storage::fake($this->disk);
    config(['pdf.temp_directory' => $this->files->path('work')]);
});

afterEach(function () {
    $this->files->delete($this->files->allFiles());
    $this->files->deleteDirectory('work');
    rmdir($this->files->path(''));
});

function watermarkTestQpdf(string ...$arguments): Process
{
    $binary = str_replace('/', DIRECTORY_SEPARATOR, config('pdf.qpdf_binary'));
    $process = new Process([$binary, ...$arguments]);
    $process->run();

    return $process;
}

test('a recoverable source is stamped and retains both original pages', function () {
    $damaged = preg_replace('/startxref\s+\d+/', "startxref\n0", testWatermarkSourcePdf(), 1);
    $this->files->put('source.pdf', $damaged);
    expect(watermarkTestQpdf('--check', $this->files->path('source.pdf'))->getExitCode())->toBe(3);

    $file = new ResearchFile(['disk' => $this->disk, 'path' => 'source.pdf', 'original_name' => 'research.pdf']);
    $response = app(PdfWatermarkService::class)->download($file, ['reader@example.test']);
    $contents = (new TestResponse($response))->streamedContent();
    $pages = (new Parser)->parseContent($contents)->getPages();

    expect($pages)->toHaveCount(2)
        ->and($pages[0]->getText())->toContain('Original first page', 'Downloaded from RIKMS', 'reader@example.test')
        ->and($pages[1]->getText())->toContain('Original second page', 'Downloaded from RIKMS', 'reader@example.test')
        ->and($this->files->get('source.pdf'))->toBe($damaged)
        ->and($this->files->allFiles('work'))->toBe([]);
});

test('password-protected PDFs fail with a clear 422 and no temporary copies', function () {
    $this->files->put('source.pdf', testWatermarkSourcePdf());
    $process = watermarkTestQpdf($this->files->path('source.pdf'), '--encrypt', 'test-open', 'test-owner', '256', '--', $this->files->path('encrypted.pdf'));
    expect($process->isSuccessful())->toBeTrue();
    $file = new ResearchFile(['disk' => $this->disk, 'path' => 'encrypted.pdf', 'original_name' => 'research.pdf']);

    try {
        app(PdfWatermarkService::class)->download($file, headers: ['Cache-Control' => 'private, no-store']);
        $this->fail('Expected the password-protected PDF to be rejected.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(422)
            ->and($exception->getMessage())->toContain('This PDF requires a password')
            ->and($exception->getHeaders())->toHaveKey('Cache-Control', 'private, no-store');
    }

    expect($this->files->allFiles('work'))->toBe([]);
});

test('stale cleanup only removes old files matching the watermark filename pattern', function () {
    $recent = PdfWatermarkTemporaryFile::create();
    $stale = PdfWatermarkTemporaryFile::create();
    $unrelated = $this->files->path('work/keep-me.pdf');
    file_put_contents($unrelated, 'unrelated');
    touch($unrelated, now()->subDays(2)->getTimestamp());
    touch($stale->path, now()->subDays(2)->getTimestamp());

    $this->artisan('rikms:prune-pdf-watermark-files')->assertSuccessful();

    expect(is_file($recent->path))->toBeTrue()
        ->and(is_file($stale->path))->toBeFalse()
        ->and(is_file($unrelated))->toBeTrue();
});
