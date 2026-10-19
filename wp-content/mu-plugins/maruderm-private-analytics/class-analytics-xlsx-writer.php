<?php

namespace Maruderm\Analytics;

use RuntimeException;
use ZipArchive;

/**
 * Minimal single-sheet XLSX writer (inline strings, bold frozen header, autofilter).
 *
 * Rows are streamed to a temporary file so large exports stay memory-safe.
 */
final class AnalyticsXlsxWriter
{
    private const MAX_COLUMNS = 26;

    /** @var resource */
    private $sheet;
    private string $sheetPath;
    private int $rowCount = 0;
    private int $columnCount;

    /** @param string[] $headers @param int[] $widths Column widths in characters. */
    public function __construct(private readonly string $sheetName, array $headers, array $widths = [])
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException(__('The PHP zip extension is required for XLSX export.', 'maruderm-analytics'));
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $this->columnCount = min(self::MAX_COLUMNS, count($headers));
        $this->sheetPath = wp_tempnam('maruderm-analytics-sheet');
        $this->sheet = fopen($this->sheetPath, 'w');
        fwrite($this->sheet, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . $this->columnsXml($widths)
            . '<sheetData>');
        $this->addRow($headers, true);
    }

    /** @param array<int, string|int|float|null> $cells Integers and floats are written as numbers. */
    public function addRow(array $cells, bool $header = false): void
    {
        $row = ++$this->rowCount;
        $xml = '<row r="' . $row . '">';

        foreach (array_slice(array_values($cells), 0, $this->columnCount) as $index => $value) {
            $reference = chr(65 + $index) . $row;
            $style = $header ? ' s="1"' : '';
            $xml .= is_int($value) || is_float($value)
                ? '<c r="' . $reference . '"' . $style . '><v>' . $value . '</v></c>'
                : '<c r="' . $reference . '"' . $style . ' t="inlineStr"><is><t xml:space="preserve">' . $this->escape((string) $value) . '</t></is></c>';
        }

        fwrite($this->sheet, $xml . '</row>');
    }

    /** Sends the workbook as a download and removes temporary files. */
    public function send(string $filename): void
    {
        $lastColumn = chr(64 + $this->columnCount);
        fwrite($this->sheet, '</sheetData><autoFilter ref="A1:' . $lastColumn . max(1, $this->rowCount) . '"/></worksheet>');
        fclose($this->sheet);

        $workbookPath = wp_tempnam('maruderm-analytics-xlsx');
        $zip = new ZipArchive();
        if ($zip->open($workbookPath, ZipArchive::OVERWRITE) !== true) {
            unlink($this->sheetPath);
            throw new RuntimeException(__('Unable to create the XLSX file.', 'maruderm-analytics'));
        }

        foreach ($this->packageParts() as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->addFile($this->sheetPath, 'xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($this->sheetPath);

        nocache_headers();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($filename) . '"');
        header('Content-Length: ' . filesize($workbookPath));
        readfile($workbookPath);
        unlink($workbookPath);
    }

    /** @return array<string, string> */
    private function packageParts(): array
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

        return [
            '[Content_Types].xml' => $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                . '</Types>',
            '_rels/.rels' => $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => $xml . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="' . $this->escape(substr($this->sheetName, 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets>'
                . '<definedNames><definedName name="_xlnm._FilterDatabase" localSheetId="0" hidden="1">\'' . $this->escape(substr($this->sheetName, 0, 31)) . '\'!$A$1:$' . chr(64 + $this->columnCount) . '$' . max(1, $this->rowCount) . '</definedName></definedNames>'
                . '</workbook>',
            'xl/_rels/workbook.xml.rels' => $xml . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                . '</Relationships>',
            'xl/styles.xml' => $xml . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
                . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
                . '</styleSheet>',
        ];
    }

    /** @param int[] $widths */
    private function columnsXml(array $widths): string
    {
        if ($widths === []) {
            return '';
        }

        $xml = '<cols>';
        foreach (array_slice(array_values($widths), 0, $this->columnCount) as $index => $width) {
            $column = $index + 1;
            $xml .= '<col min="' . $column . '" max="' . $column . '" width="' . max(4, (int) $width) . '" customWidth="1"/>';
        }

        return $xml . '</cols>';
    }

    private function escape(string $value): string
    {
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';

        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
