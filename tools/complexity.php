<?php

declare(strict_types=1);

/*
 * Complexity budgets of Spec V4.3.3 §13, measured over src/ with
 * nikic/php-parser: cyclomatic complexity ≤ 10, nesting ≤ 3 and parameters
 * ≤ 4 per method fail the gate; more than 10 public methods per class is
 * reported only (soft budget). Cognitive complexity ≤ 15 is checked by
 * PHPStan with tomasvotruba/cognitive-complexity (phpstan-complexity.neon).
 *
 * A breach listed in tools/complexity-baseline.json, with its reason, is
 * accepted at the recorded value. The baseline can only shrink: an entry
 * that no longer breaches, or breaches by another amount, fails until the
 * file is updated.
 *
 * Cyclomatic complexity counts 1 plus each if, elseif, loop, catch, case,
 * non-default match arm, ternary and boolean operator (&&, ||, and, or,
 * xor), as PHPMD does; `??` is not counted.
 *
 * Usage: php tools/complexity.php
 */

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$budgets = ['cyclomatic' => 10, 'nesting' => 3, 'parameters' => 4];
$softPublicMethods = 10;

$isDecision = static fn(Node $node): bool => $node instanceof Node\Stmt\If_
    || $node instanceof Node\Stmt\ElseIf_
    || $node instanceof Node\Stmt\For_
    || $node instanceof Node\Stmt\Foreach_
    || $node instanceof Node\Stmt\While_
    || $node instanceof Node\Stmt\Do_
    || $node instanceof Node\Stmt\Catch_
    || ($node instanceof Node\Stmt\Case_ && $node->cond !== null)
    || ($node instanceof Node\MatchArm && $node->conds !== null)
    || $node instanceof Node\Expr\Ternary
    || $node instanceof Node\Expr\BinaryOp\BooleanAnd
    || $node instanceof Node\Expr\BinaryOp\BooleanOr
    || $node instanceof Node\Expr\BinaryOp\LogicalAnd
    || $node instanceof Node\Expr\BinaryOp\LogicalOr
    || $node instanceof Node\Expr\BinaryOp\LogicalXor;

$opensBlock = static fn(Node $node): bool => $node instanceof Node\Stmt\If_
    || $node instanceof Node\Stmt\For_
    || $node instanceof Node\Stmt\Foreach_
    || $node instanceof Node\Stmt\While_
    || $node instanceof Node\Stmt\Do_
    || $node instanceof Node\Stmt\Switch_
    || $node instanceof Node\Stmt\TryCatch;

/** @param array<mixed> $nodes */
$nesting = static function (array $nodes, int $depth) use (&$nesting, $opensBlock): int {
    $deepest = $depth;

    foreach ($nodes as $node) {
        if (!$node instanceof Node) {
            continue;
        }

        $inner = $opensBlock($node) ? $depth + 1 : $depth;
        $deepest = max($deepest, $inner);

        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->{$name};
            $deepest = max($deepest, $nesting(is_array($child) ? $child : [$child], $inner));
        }
    }

    return $deepest;
};

$parser = (new ParserFactory())->createForNewestSupportedVersion();
$finder = new NodeFinder();
$measured = [];
$soft = [];
$methods = 0;

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));

foreach ($files as $file) {
    if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
        continue;
    }

    $ast = (new NodeTraverser(new NameResolver()))->traverse($parser->parse((string) file_get_contents($file->getPathname())) ?? []);

    foreach ($finder->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
        $className = $class->namespacedName?->toString() ?? (string) $class->name;
        $public = 0;

        foreach ($class->getMethods() as $method) {
            ++$methods;
            $symbol = $className . '::' . $method->name->toString();
            $stmts = $method->stmts ?? [];

            if ($method->isPublic() && $method->name->toLowerString() !== '__construct') {
                ++$public;
            }

            $values = [
                'cyclomatic' => 1 + count($finder->find($stmts, $isDecision)),
                'nesting' => $nesting($stmts, 0),
                'parameters' => count($method->params),
            ];

            foreach ($budgets as $metric => $budget) {
                if ($values[$metric] > $budget) {
                    $measured[$symbol . ' ' . $metric] = $values[$metric];
                }
            }
        }

        if ($public > $softPublicMethods) {
            $soft[] = sprintf('%s has %d public methods (soft budget %d)', $className, $public, $softPublicMethods);
        }
    }
}

$baselineFile = __DIR__ . '/complexity-baseline.json';
$baseline = json_decode((string) file_get_contents($baselineFile), true, 8, JSON_THROW_ON_ERROR);
$accepted = [];

foreach ((array) ($baseline['accepted'] ?? []) as $entry) {
    $entry = (array) $entry;
    $accepted[$entry['symbol'] . ' ' . $entry['metric']] = (int) $entry['value'];
}

$failures = [];

foreach ($measured as $key => $value) {
    if (!array_key_exists($key, $accepted)) {
        $failures[] = sprintf('new breach: %s = %d', $key, $value);
    } elseif ($accepted[$key] !== $value) {
        $failures[] = sprintf('baseline drift: %s is %d, baseline says %d (update the baseline)', $key, $value, $accepted[$key]);
    }
}

foreach (array_diff_key($accepted, $measured) as $key => $value) {
    $failures[] = sprintf('stale baseline entry: %s no longer breaches (remove it)', $key);
}

foreach ($soft as $line) {
    fwrite(STDOUT, 'soft: ' . $line . "\n");
}

foreach ($failures as $line) {
    fwrite(STDERR, $line . "\n");
}

fwrite(STDOUT, sprintf(
    "complexity: %d methods measured; budgets cyclomatic ≤ %d, nesting ≤ %d, parameters ≤ %d; %d baselined, %d failures\n",
    $methods,
    $budgets['cyclomatic'],
    $budgets['nesting'],
    $budgets['parameters'],
    count($accepted),
    count($failures),
));

exit($failures === [] ? 0 : 1);
