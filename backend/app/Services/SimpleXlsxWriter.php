<?php

namespace App\Services;

use RuntimeException;
use ZipArchive;

/**
 * Minimal, dependency-free XLSX writer.
 *
 * Builds a one-sheet workbook from `[[header1, header2, ...], [row1col1, row1col2, ...], ...]`.
 * Cell values are coerced to string | int | float. Dates should be passed as 'YYYY-MM-DD' strings
 * — Excel reads them as text, which is fine for finance exports where traceability beats
 * date-math-in-the-sheet. Keeps the surface tiny so we don't ship a 10 MB dependency.
 *
 * Usage:
 *   $file = SimpleXlsxWriter::make('customers', ['id', 'name', 'email'], $rows);
 *   return response()->download($file, 'clients.xlsx')->deleteFileAfterSend(true);
 */
class SimpleXlsxWriter
{
    /**
     * Build an .xlsx file at a temp path and return the absolute path.
     *
     * @param  string  $sheetName  Max 31 chars, no / \ ? * [ ] :
     * @param  array<int,string>  $headers
     * @param  iterable<int,array<int,mixed>>  $rows
     */
    public static function make(string $sheetName, array $headers, iterable $rows): string
    {
        $sheetName = self::sanitizeSheetName($sheetName);

        $path = tempnam(sys_get_temp_dir(), 'xlsx_').'.xlsx';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Cannot create xlsx archive at '.$path);
        }

        $zip->addFromString('[Content_Types].xml', self::contentTypes());
        $zip->addFromString('_rels/.rels', self::rootRels());
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRels());
        $zip->addFromString('xl/workbook.xml', self::workbook($sheetName));
        $zip->addFromString('xl/styles.xml', self::styles());
        $zip->addFromString('xl/sharedStrings.xml', self::emptySharedStrings());
        $zip->addFromString('xl/worksheets/sheet1.xml', self::sheet($headers, $rows));

        $zip->close();

        return $path;
    }

    private static function sanitizeSheetName(string $name): string
    {
        $name = preg_replace('#[\\\\/\?\*\[\]:]+#', ' ', $name) ?? 'Export';
        $name = trim($name);
        if ($name === '') {
            $name = 'Export';
        }

        return mb_substr($name, 0, 31);
    }

    private static function contentTypes(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>
  <Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>
</Types>
XML;
    }

    private static function rootRels(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>
XML;
    }

    private static function workbookRels(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>
  <Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>
</Relationships>
XML;
    }

    private static function workbook(string $sheetName): string
    {
        $safeName = htmlspecialchars($sheetName, ENT_XML1 | ENT_COMPAT, 'UTF-8');

        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="{$safeName}" sheetId="1" r:id="rId1"/>
  </sheets>
</workbook>
XML;
    }

    private static function styles(): string
    {
        // Two style slots : 0 = default, 1 = bold header.
        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">
  <fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>
  <fills count="1"><fill><patternFill patternType="none"/></fill></fills>
  <borders count="1"><border/></borders>
  <cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>
  <cellXfs count="2">
    <xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>
    <xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>
  </cellXfs>
</styleSheet>
XML;
    }

    private static function emptySharedStrings(): string
    {
        return <<<XML
<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="0" uniqueCount="0"/>
XML;
    }

    /** @param iterable<int,array<int,mixed>> $rows */
    private static function sheet(array $headers, iterable $rows): string
    {
        $buf = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?>\n";
        $buf .= "<worksheet xmlns=\"http://schemas.openxmlformats.org/spreadsheetml/2006/main\"><sheetData>";

        // Header row (style 1 = bold).
        $buf .= self::row(1, $headers, 1);

        $r = 2;
        foreach ($rows as $row) {
            $buf .= self::row($r, $row, 0);
            $r++;
        }

        $buf .= '</sheetData></worksheet>';

        return $buf;
    }

    /** @param array<int,mixed> $cells */
    private static function row(int $index, array $cells, int $style): string
    {
        $out = '<row r="'.$index.'">';
        $col = 0;
        foreach ($cells as $cell) {
            $ref = self::colLetter($col).$index;
            if (is_int($cell) || is_float($cell)) {
                $out .= '<c r="'.$ref.'" s="'.$style.'"><v>'.$cell.'</v></c>';
            } else {
                $text = $cell === null ? '' : (string) $cell;
                $out .= '<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'
                    .htmlspecialchars($text, ENT_XML1 | ENT_COMPAT, 'UTF-8').'</t></is></c>';
            }
            $col++;
        }
        $out .= '</row>';

        return $out;
    }

    private static function colLetter(int $index): string
    {
        $letters = '';
        $n = $index;
        while (true) {
            $letters = chr(65 + ($n % 26)).$letters;
            $n = intdiv($n, 26) - 1;
            if ($n < 0) {
                break;
            }
        }

        return $letters;
    }
}
