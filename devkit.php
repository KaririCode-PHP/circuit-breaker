<?php

declare(strict_types=1);

// KaririCode Devkit (kcode) installs the toolchain into .kcode/ and runs it
// with the configs committed at the root (ADR-005). Versions are exact, so
// every run uses the toolchain the gates were last verified with (§32).
return [
    // A service calls its dependencies through breakers on the requests it
    // serves: the lanes count the instructions of an admitted call and of a
    // rejection by an open circuit, and `composer perf-cachegrind` fails when
    // one grows more than 1% (§13.4, E-078; ADR-008).
    'performance' => [
        'benchmarks' => [
            'circuit-breaker-execute' => ['script' => 'tools/quality/lane-execute.php'],
            'circuit-breaker-reject' => ['script' => 'tools/quality/lane-reject.php'],
        ],
        'modes' => ['opcache', 'jit'],
        'tolerance' => 0.01,
        'instruction_baseline' => 'tools/quality/devkit-instructions.json',
    ],
    'quality_profile' => 'kariricode',
    'root_configs' => true,
    'tools' => [
        'phpunit' => '11.5.56',
        'phpstan' => '2.3.7',
        'psalm' => '6.19.1',
        'php-cs-fixer' => '3.95.27',
        'infection/infection' => '0.35.5',
        'tomasvotruba/cognitive-complexity' => '1.2.0',
    ],
];
