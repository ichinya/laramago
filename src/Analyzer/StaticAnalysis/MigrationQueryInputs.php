<?php

declare(strict_types=1);

namespace Ichinya\Laramago\Analyzer\StaticAnalysis;

use PhpParser\Node;
use PhpParser\NodeFinder;

/** Query input proofs are tied to individual expressions, never to a variable name across scopes. */
final class MigrationQueryInputs
{
    /** A builder is usable only as a subquery, never as a scalar argument. */
    public static function source(Node\Expr $value): ?string
    {
        if ($value instanceof Node\Expr\BinaryOp\Coalesce && is_scalar(PhpSource::value($value->right))) {
            $value = $value->left;
        } elseif ($value instanceof Node\Expr\Ternary && $value->if !== null && PhpSource::value($value->else) === null) {
            $value = $value->if;
        }
        if (! $value instanceof Node\Expr\MethodCall || ! self::onDatabase($value)) { return null; }
        if (self::method($value, ['max', 'min', 'value']) && self::positional($value, 1)
            && $value->args[0]->value instanceof Node\Scalar\String_) {
            return 'scalar';
        }

        return self::having($value) ? 'subquery' : null;
    }

    public static function having(Node\Expr\MethodCall $call): bool
    {
        return self::method($call, ['havingraw']) && self::positional($call, 1)
            && $call->args[0]->value instanceof Node\Scalar\String_
            && preg_match('/^\s*count\s*\(\s*\*\s*\)\s*(?:>|>=|=|<|<=)\s*[0-9]+\s*$/iD', $call->args[0]->value->value) === 1;
    }

    /** @param array<int, Node\Expr> $bindings */
    public static function subquery(Node\Expr\MethodCall $call, array $bindings): bool
    {
        if (! self::positional($call, 2) || ! $call->args[1]->value instanceof Node\Scalar\String_
            || ! $call->args[0]->value instanceof Node\Expr\Variable) { return false; }
        $builder = $bindings[spl_object_id($call->args[0]->value)] ?? null;

        return $builder instanceof Node\Expr\MethodCall && self::having($builder);
    }

    /** Only the comparison value is a data argument. Never infer a column or operator. */
    public static function comparison(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $call): ?Node\Expr
    {
        if (! $call instanceof Node\Expr\MethodCall || ! self::method($call, ['where', 'orwhere'])) { return null; }
        $count = count($call->args);
        if (! in_array($count, [2, 3], true) || ! self::positional($call, $count)
            || ! $call->args[0]->value instanceof Node\Scalar\String_
            || ($count === 3 && ! $call->args[1]->value instanceof Node\Scalar\String_)) { return null; }

        return $call->args[$count - 1]->value;
    }

    /**
     * @param array<array-key, Node> $nodes
     * @param callable(array):array<string,int> $writes
     * @return array<int, true>
     */
    public static function rows(array $nodes, callable $writes): array
    {
        $inputs = [];
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($nodes, Node\Expr\MethodCall::class) as $call) {
            if (! self::method($call, ['chunk', 'chunkbyid', 'chunkbyiddesc', 'orderedchunkbyid'])
                || ! self::onDatabase($call)) { continue; }
            $callback = PhpSource::argument($call->args, 1, 'callback');
            if (! $callback instanceof Node\Expr\Closure || count($callback->stmts) !== 1) { continue; }
            $loop = $callback->stmts[0];
            $batch = $callback->params[0] ?? null;
            if (! $loop instanceof Node\Stmt\Foreach_ || $loop->byRef || $loop->keyVar !== null
                || ! $batch instanceof Node\Param || $batch->byRef || $batch->variadic
                || ! $batch->var instanceof Node\Expr\Variable || ! is_string($batch->var->name)
                || ! $loop->expr instanceof Node\Expr\Variable || $loop->expr->name !== $batch->var->name
                || ! $loop->valueVar instanceof Node\Expr\Variable || ! is_string($loop->valueVar->name)) { continue; }
            $row = $loop->valueVar->name;
            if ($row === $batch->var->name || self::reserved($row) || isset($writes($loop->stmts)[$row])
                || $finder->findFirst([...$callback->params, ...$callback->uses], static fn (Node $node): bool =>
                    $node instanceof Node\Expr\Variable && $node->name === $row) !== null) { continue; }
            // Any other mention can replace, alias or mutate the row. Only direct
            // property reads and two-argument data_get on this row are inputs.
            $reads = [];
            $safe = [];
            foreach ($finder->findInstanceOf($loop->stmts, Node\Expr\PropertyFetch::class) as $property) {
                if ($property->var instanceof Node\Expr\Variable && $property->var->name === $row
                    && $property->name instanceof Node\Identifier) {
                    $reads[spl_object_id($property->var)] = true;
                    $safe[spl_object_id($property)] = true;
                }
            }
            foreach ($finder->findInstanceOf($loop->stmts, Node\Expr\FuncCall::class) as $get) {
                if (! $get->name instanceof Node\Name || strcasecmp($get->name->toString(), 'data_get') !== 0
                    || ! self::positional($get, 2)) { continue; }
                [$target, $key] = $get->args;
                if ($target->value instanceof Node\Expr\Variable && $target->value->name === $row
                    && $key->value instanceof Node\Scalar\String_ && preg_match('/^\w+$/D', $key->value->value)) {
                    $reads[spl_object_id($target->value)] = true;
                    $safe[spl_object_id($get)] = true;
                }
            }
            if ($finder->findFirst($loop->stmts, static fn (Node $node): bool =>
                $node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike
                || ($node instanceof Node\Expr\Variable && (! is_string($node->name) || $node->name === $batch->var->name
                    || ($node->name === $row && ! isset($reads[spl_object_id($node)]))))) === null) {
                $inputs += $safe;
            }
        }

        return $inputs;
    }

    private static function reserved(string $name): bool
    {
        return in_array($name, ['this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'], true);
    }

    private static function method(Node\Expr\MethodCall $call, array $methods): bool
    {
        return $call->name instanceof Node\Identifier && in_array(strtolower($call->name->toString()), $methods, true);
    }

    /** All links and callback bodies are still checked by SchemaIndex. */
    private static function onDatabase(Node\Expr\MethodCall $call): bool
    {
        [$root] = PhpSource::chain($call);

        return $root instanceof Node\Expr\StaticCall && MigrationMetadataRead::database($root)
            && $root->name instanceof Node\Identifier && in_array(strtolower($root->name->toString()), ['table', 'query'], true);
    }

    private static function positional(Node\Expr\CallLike $call, int $count): bool
    {
        foreach ($call->args as $arg) {
            if (! $arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef) { return false; }
        }

        return count($call->args) === $count;
    }
}
