<?php

namespace App\Services\Analytics;

use RuntimeException;
use ZipArchive;

class ProjectReportWorkbookTable
{
    /**
     * Add a native Excel table to the second worksheet of the streaming export.
     *
     * @param  list<string>  $headers
     */
    public function add(string $path, array $headers, int $headerRow, int $lastRow): void
    {
        $archive = new ZipArchive;
        if ($archive->open($path) !== true) {
            throw new RuntimeException('Could not open the exported workbook.');
        }

        $sheetFile = tmpfile();
        try {
            if ($lastRow > $headerRow) {
                if ($sheetFile === false) {
                    throw new RuntimeException('Could not reserve a worksheet file.');
                }
                $this->addTable($archive, $sheetFile, $headers, $headerRow, $lastRow);
            }

            $this->insertBefore($archive, 'xl/workbook.xml', '</workbook>',
                '<calcPr calcMode="autoNoTable" iterate="1" iterateCount="100" iterateDelta="0.001"/>');
        } finally {
            $closed = $archive->close();
            if (is_resource($sheetFile)) {
                fclose($sheetFile);
            }
        }

        if (! $closed) {
            throw new RuntimeException('Could not save the exported workbook.');
        }
    }

    /** @param resource $sheetFile */
    private function addTable(ZipArchive $archive, $sheetFile, array $headers, int $headerRow, int $lastRow): void
    {
        $sheet = 'xl/worksheets/sheet2.xml';
        $end = '</worksheet>';
        $size = $archive->statName($sheet)['size'] ?? 0;
        $input = $archive->getStream($sheet);
        if ($input === false) {
            throw new RuntimeException('Could not read the Report Data worksheet.');
        }
        try {
            if ($size <= strlen($end)
                || stream_copy_to_stream($input, $sheetFile, $size - strlen($end)) !== $size - strlen($end)
                || stream_get_contents($input) !== $end) {
                throw new RuntimeException('Unexpected Report Data worksheet format.');
            }
        } finally {
            fclose($input);
        }

        $relationships = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        fwrite($sheetFile, '<tableParts count="1"><tablePart xmlns:r="'.$relationships.'" r:id="rId1"/></tableParts>'.$end);
        fflush($sheetFile);

        $lastColumn = '';
        for ($column = count($headers) + 1; $column > 0; $column = intdiv($column - 1, 26)) {
            $lastColumn = chr(65 + ($column - 1) % 26).$lastColumn;
        }
        $range = 'B'.$headerRow.':'.$lastColumn.$lastRow;
        $columns = '';
        foreach ($headers as $index => $header) {
            $columns .= '<tableColumn id="'.($index + 1).'" name="'.htmlspecialchars($header, ENT_XML1 | ENT_QUOTES, 'UTF-8').'"/>';
        }
        $table = '<table xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" id="1" name="ReportData" displayName="ReportData" ref="'.$range.'" totalsRowShown="0">'
            .'<autoFilter ref="'.$range.'"/><tableColumns count="'.count($headers).'">'.$columns.'</tableColumns>'
            .'<tableStyleInfo name="TableStyleMedium2" showFirstColumn="0" showLastColumn="0" showRowStripes="1" showColumnStripes="0"/></table>';

        if (! $archive->addFile(stream_get_meta_data($sheetFile)['uri'], $sheet)
            || ! $archive->addFromString('xl/tables/table1.xml', $table)
            || ! $archive->addFromString('xl/worksheets/_rels/sheet2.xml.rels',
                '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="'.$relationships.'/table" Target="../tables/table1.xml"/></Relationships>')) {
            throw new RuntimeException('Could not add the Report Data table.');
        }
        $this->insertBefore($archive, '[Content_Types].xml', '</Types>',
            '<Override PartName="/xl/tables/table1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.table+xml"/>');
    }

    private function insertBefore(ZipArchive $archive, string $file, string $closingTag, string $xml): void
    {
        $contents = $archive->getFromName($file);
        if ($contents === false || ! str_contains($contents, $closingTag)
            || ! $archive->addFromString($file, str_replace($closingTag, $xml.$closingTag, $contents))) {
            throw new RuntimeException('Could not update Excel workbook metadata.');
        }
    }
}
