<?php

/*
| Architecture rules from CLAUDE.md and the ADRs, enforced on every test run.
*/

arch('no debugging calls are left in application code')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'die'])
    ->not->toBeUsed();

arch('application code uses strict PHP')
    ->preset()->php();

arch('application code avoids insecure functions')
    ->preset()->security();

arch('the money kernel is plain PHP with no Laravel dependency (ADR 0001)')
    ->expect('App\Domain\Money')
    ->not->toUse('Illuminate');
