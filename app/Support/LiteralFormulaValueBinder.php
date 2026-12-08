<?php

namespace App\Support;

use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;

/**
 * Default value binder for every Excel export/import.
 *
 * PhpSpreadsheet turns any string that starts with "=" into a live formula.
 * Exported cells hold data that came from uploads and manual entry, so a
 * value such as =HYPERLINK(...) or =cmd|... would run when a user opens the
 * file. Such strings are kept as literal text; every other value keeps the
 * package's normal typing (numbers, dates, arrays as JSON).
 */
class LiteralFormulaValueBinder extends DefaultValueBinder
{
    public function bindValue(Cell $cell, $value)
    {
        if (is_string($value) && strlen($value) > 1 && $value[0] === '=') {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
