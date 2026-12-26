<?php

declare(strict_types=1);

namespace Files\Infrastructure\Vaulter\Sheets;

use stdClass;
use Vaulter\Sheets\Contracts\WorkbookExchangeRuntime;
use Vaulter\Sheets\Data\WorkbookProblem;
use Vaulter\Sheets\Exchange\ExchangeWire;
use Vaulter\Sheets\Runtime\CanonicalJson;
use Vaulter\Sheets\Runtime\StrictJson;

final readonly class CsvFormulaInjectionSanitizer implements WorkbookExchangeRuntime
{
    public function __construct(private WorkbookExchangeRuntime $runtime) {}

    public function exchange(stdClass $request): stdClass
    {
        if (($request->format ?? null) !== 'csv') {
            return $this->runtime->exchange($request);
        }
        if ($request->operation === 'export') {
            $request = clone $request;
            $request->options = clone $request->options;
            $request->options->formula_injection_mode = 'SingleQuote';

            return $this->runtime->exchange($request);
        }

        $response = $this->runtime->exchange($request);
        $workbook = StrictJson::decode(ExchangeWire::decodeOutput($response));
        if (! ($workbook->native->sheets ?? null) instanceof stdClass) {
            throw new WorkbookProblem('runtime_failed', 503);
        }
        // Work on parsed text cells so quoted separators, numeric values and embedded newlines retain their meaning.
        foreach ($workbook->native->sheets as $sheet) {
            foreach ($sheet->cellData ?? [] as $row) {
                foreach ($row as $cell) {
                    if (is_string($cell->v ?? null) && preg_match('/^ *[=+@\-\t\r\n|＝＋－＠]/u', $cell->v)) {
                        $cell->v = "'".$cell->v;
                    }
                }
            }
        }
        $workbook->native->locale = config('vaulter-sheets.locale', 'ruRU');
        $bytes = CanonicalJson::encode($workbook);
        $response->output_b64 = base64_encode($bytes);
        $response->report->output_sha256 = $response->output_sha256 = hash('sha256', $bytes);

        return $response;
    }
}
