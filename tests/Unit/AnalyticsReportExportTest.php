<?php

namespace Tests\Unit;

use App\Exports\AnalyticsReportExport;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;

class AnalyticsReportExportTest extends TestCase
{
    public function test_report_labels_are_literal_text_and_counts_remain_numeric(): void
    {
        $sheet = (new Spreadsheet)->getActiveSheet();
        $export = new AnalyticsReportExport([]);
        $export->bindValue($sheet->getCell('A1'), '=1+1');
        $export->bindValue($sheet->getCell('B1'), 4);

        $label = $sheet->getCell('A1');
        $this->assertSame(DataType::TYPE_STRING, $label->getDataType());
        $this->assertSame('=1+1', $label->getValue());
        $count = $sheet->getCell('B1');
        $this->assertSame(DataType::TYPE_NUMERIC, $count->getDataType());
        $this->assertSame(4, $count->getValue());
    }
}
