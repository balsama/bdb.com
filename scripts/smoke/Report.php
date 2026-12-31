<?php

namespace Bdb\Smoke;

/**
 * Prints check results and works out the exit code.
 */
class Report
{
    private int $passed = 0;
    private int $failed = 0;

    public function check(string $label, bool $ok, string $detail = ''): bool
    {
        $ok ? $this->passed++ : $this->failed++;
        echo ($ok ? '  ok    ' : '  FAIL  ') . $label . (!$ok && $detail !== '' ? "\n          $detail" : '') . "\n";
        return $ok;
    }

    public function finish(): never
    {
        echo "\n$this->passed passed, $this->failed failed\n";
        exit($this->failed ? 1 : 0);
    }
}
