<?php

namespace Tests\Unit;

use App\Services\Hris\Payroll\Q;
use PHPUnit\Framework\TestCase;

/** Amounts as text (the lines of the slip, the reports): the same text as before, and no deprecation on each call. */
class QTextTest extends TestCase
{
    public function test_text_keeps_the_value_and_raises_no_deprecation(): void
    {
        $raised = 0;
        set_error_handler(function () use (&$raised) {
            $raised++;

            return true;
        }, E_USER_DEPRECATED | E_DEPRECATED);
        try {
            $out = array_map(fn ($v) => Q::text($v), ['123.4500', '7319555', '-250000.50', '0.00000000001', '0.00000000005', '0', '1e3', 12.5, '-0.0']);
        } finally {
            restore_error_handler();
        }
        $this->assertSame(['123.45', '7319555', '-250000.5', '0', '0.0000000001', '0', '1000', '12.5', '0'], $out);
        $this->assertSame(0, $raised);
    }
}
