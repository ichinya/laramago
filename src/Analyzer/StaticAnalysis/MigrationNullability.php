<?php

declare(strict_types=1);

namespace Ichinya\Laramago\Analyzer\StaticAnalysis;

use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * A resumable change is unconditional on success when its only skip is
 * equality with a fresh snapshot of that very column's nullability.
 * This proof covers one Schema call. SchemaIndex still scans every effect.
 */
final class MigrationNullability
{
    /** @param list<string> $tables */
    private function __construct(
        public readonly Node\Expr\StaticCall $schema,
        public readonly Node\Stmt\Foreach_ $loop,
        public readonly array $tables,
        public readonly string $column,
        public readonly string $typeMethod,
        public readonly bool $nullable,
    ) {}

    public static function prove(Node\Stmt\Class_ $class, Node\Expr\CallLike $call, Node\Stmt\ClassMethod $helper): ?self
    {
        if (! self::positional($call, 2) || count($helper->params) !== 2) { return null; }
        $nullable = PhpSource::value($call->args[0]->value);
        $source = self::variable($call->args[1]->value);
        if (! is_bool($nullable) || $source === null) { return null; }
        [$flag, $map] = $helper->params;
        $target = self::variable($flag->var);
        $current = self::variable($map->var);
        if ($target === null || $current === null || $flag->byRef || $map->byRef || $flag->variadic || $map->variadic
            || ! $flag->type instanceof Node\Identifier || strtolower($flag->type->toString()) !== 'bool'
            || ! $map->type instanceof Node\Identifier || strtolower($map->type->toString()) !== 'array') { return null; }

        $body = $helper->stmts ?? [];
        $assignment = self::assignment(array_shift($body));
        $action = self::variable($assignment?->var);
        $closure = $assignment?->expr;
        $invocations = ($body[0] ?? null) instanceof Node\Stmt\If_ ? 2 : 1;
        if ($action === null || ! $closure instanceof Node\Expr\Closure || $closure->params !== []
            || ! self::captures($closure, [$target, $current]) || count($closure->stmts) !== 1
            || ! self::dispatch($body, $action)
            || ! self::onlyUses($helper->stmts, [$target => 4, $current => 2, $action => 1 + $invocations])) {
            return null;
        }
        $loop = $closure->stmts[0];
        $name = self::loopVariable($loop);
        if ($name === null || ! $loop instanceof Node\Stmt\Foreach_ || count($loop->stmts) > 64
            || count(array_unique([$name, $action, $current, $target])) !== 4) { return null; }
        $tables = MigrationTableLoop::tablesFor($loop->expr, $class);
        $guard = $loop->stmts[0] ?? null;
        if (! $tables || ! $guard instanceof Node\Stmt\If_ || $guard->else !== null || $guard->elseifs !== []
            || count($guard->stmts) !== 1 || ! $guard->stmts[0] instanceof Node\Stmt\Continue_ || $guard->stmts[0]->num !== null
            || ! $guard->cond instanceof Node\Expr\BinaryOp\Identical || self::variable($guard->cond->right) !== $target
            || ! self::indexed($guard->cond->left, $current, $name)) { return null; }

        $schema = null;
        foreach (array_slice($loop->stmts, 1) as $statement) {
            $expr = $statement instanceof Node\Stmt\Expression ? $statement->expr : null;
            if ($expr instanceof Node\Expr\StaticCall && self::named($expr, 'table') && $expr->class instanceof Node\Name
                && in_array(strtolower($expr->class->toString()), ['schema', 'illuminate\\support\\facades\\schema'], true)) {
                if ($schema !== null) { return null; }
                $schema = $expr;
            } elseif (! self::straightLine($statement)) { return null; }
        }
        if ($schema === null || ! self::positional($schema, 2) || self::variable($schema->args[0]->value) !== $name) { return null; }
        $blueprint = $schema->args[1]->value;
        if (! $blueprint instanceof Node\Expr\Closure || ! self::captures($blueprint, [$target])
            || count($blueprint->params) !== 1 || count($blueprint->stmts) !== 1
            || ! $blueprint->stmts[0] instanceof Node\Stmt\Expression) { return null; }
        [$receiver, $chain] = PhpSource::chain($blueprint->stmts[0]->expr);
        if (count($chain) !== 3 || self::variable($receiver) === null || self::variable($receiver) !== self::variable($blueprint->params[0]->var)
            || ! self::positional($chain[0], 1) || ! $chain[0]->name instanceof Node\Identifier
            || ! self::named($chain[1], 'nullable') || ! self::positional($chain[1], 1) || self::variable($chain[1]->args[0]->value) !== $target
            || ! self::named($chain[2], 'change') || $chain[2]->args !== []) { return null; }
        $column = PhpSource::value($chain[0]->args[0]->value);
        if (! is_string($column) || ! self::snapshot($class, $call, $source, $tables, $column)) { return null; }

        return new self($schema, $loop, $tables, $column, strtolower($chain[0]->name->toString()), $nullable);
    }

    /** @param list<string> $tables */
    private static function snapshot(Node\Stmt\Class_ $class, Node\Expr\CallLike $call, string $source, array $tables, string $column): bool
    {
        $up = $class->getMethod('up')?->stmts ?? [];
        $last = array_pop($up);
        if (! $last instanceof Node\Stmt\Expression || $last->expr !== $call || ! self::onlyUses($up, [$source => 1])
            || (new NodeFinder)->findFirstInstanceOf($up, Node\Stmt\Return_::class) !== null) { return false; }
        $read = null;
        foreach ($up as $statement) {
            $assign = self::assignment($statement);
            if (self::variable($assign?->var) === $source) {
                $read = $assign->expr;
            } elseif ($read !== null && ! self::abortGuard($statement)) {
                if (! $statement instanceof Node\Stmt\Foreach_) { return false; }
                foreach ($statement->stmts as $check) {
                    if (! self::abortGuard($check) && self::assignment($check) === null) { return false; }
                }
            }
        }
        if (! $read instanceof Node\Expr\MethodCall || self::variable($read->var) !== 'this' || $read->args !== []
            || ! $read->name instanceof Node\Identifier) { return false; }
        $method = $class->getMethod($read->name->toString());
        if ($method === null || ! $method->isPrivate() || $method->params !== [] || $method->byRef) { return false; }
        $body = $method->stmts ?? [];
        $return = array_pop($body);
        $loop = array_pop($body);
        $init = self::assignment(array_pop($body));
        $map = self::variable($init?->var);
        $name = self::loopVariable($loop);
        if ($map === null || $name === null || ! $return instanceof Node\Stmt\Return_ || self::variable($return->expr) !== $map
            || ! $init->expr instanceof Node\Expr\Array_ || $init->expr->items !== []
            || ! $loop instanceof Node\Stmt\Foreach_ || MigrationTableLoop::tablesFor($loop->expr, $class) !== $tables
            || ! self::onlyUses($body, [$map => 0, $name => 0])) { return false; }
        foreach ($body as $statement) { if (! self::abortGuard($statement)) { return false; } }

        $steps = $loop->stmts;
        $fetch = self::assignment(array_shift($steps));
        $metadata = self::variable($fetch?->var);
        $lookup = $fetch?->expr;
        $save = self::assignment(array_pop($steps));
        if ($metadata === null || count(array_unique([$name, $map, $metadata])) !== 3 || $save === null
            || ! self::indexed($save->var, $map, $name) || ! $lookup instanceof Node\Expr\MethodCall
            || ! MigrationMetadataRead::collection($lookup) || ! self::positional($lookup, 2)
            || PhpSource::value($lookup->args[0]->value) !== 'name' || PhpSource::value($lookup->args[1]->value) !== $column) { return false; }
        $get = $lookup->var->args[0]->value;
        if (! $get instanceof Node\Expr\StaticCall || ! self::named($get, 'getColumns')
            || ! self::positional($get, 1) || self::variable($get->args[0]->value) !== $name) { return false; }
        foreach ($steps as $guard) {
            if (! self::abortGuard($guard) || ! $guard->cond instanceof Node\Expr\BinaryOp\Identical
                || self::variable($guard->cond->left) !== $metadata || PhpSource::value($guard->cond->right) !== null) { return false; }
        }
        $value = $save->expr;
        if ($value instanceof Node\Expr\BinaryOp\Coalesce && PhpSource::value($value->right) === false) { $value = $value->left; }

        return $value instanceof Node\Expr\ArrayDimFetch && self::variable($value->var) === $metadata
            && PhpSource::value($value->dim) === 'nullable';
    }

    /** Direct invocation or transaction, optionally selected by an early-return branch.
     * @param list<Node\Stmt> $body
     */
    private static function dispatch(array $body, string $action): bool
    {
        $branch = $body[0] ?? null;
        if ($branch instanceof Node\Stmt\If_) {
            if ($branch->else !== null || $branch->elseifs !== [] || count($branch->stmts) !== 2
                || ! self::invoke($branch->stmts[0], $action) || ! $branch->stmts[1] instanceof Node\Stmt\Return_
                || $branch->stmts[1]->expr !== null) { return false; }
            array_shift($body);
        }
        $last = array_pop($body);
        if ($last instanceof Node\Stmt\TryCatch) {
            if ($last->catches !== [] || count($last->stmts) !== 1) { return false; }
            foreach ($last->finally?->stmts ?? [] as $step) { if (! self::straightLine($step)) { return false; } }
            $last = $last->stmts[0];
        }
        foreach ($body as $step) { if (! self::straightLine($step)) { return false; } }

        return self::invoke($last, $action);
    }

    private static function invoke(?Node $statement, string $action): bool
    {
        $call = $statement instanceof Node\Stmt\Expression ? $statement->expr : null;
        if ($call instanceof Node\Expr\FuncCall) { return self::variable($call->name) === $action && $call->args === []; }

        return $call instanceof Node\Expr\StaticCall && MigrationMetadataRead::database($call)
            && self::named($call, 'transaction') && self::positional($call, 1) && self::variable($call->args[0]->value) === $action;
    }

    /** Only side work that cannot bypass the change. Calls are still scanned normally. */
    private static function straightLine(Node\Stmt $statement): bool
    {
        if ($statement instanceof Node\Stmt\If_ && $statement->else === null && $statement->elseifs === [] && count($statement->stmts) === 1) {
            $statement = $statement->stmts[0];
        }
        if (! $statement instanceof Node\Stmt\Expression) { return false; }
        $expr = $statement->expr;

        return $expr instanceof Node\Expr\Assign || $expr instanceof Node\Expr\MethodCall
            || ($expr instanceof Node\Expr\StaticCall && MigrationMetadataRead::foreignKeys($expr));
    }

    private static function abortGuard(Node\Stmt $statement): bool
    {
        return $statement instanceof Node\Stmt\If_ && $statement->else === null && $statement->elseifs === []
            && count($statement->stmts) === 1 && $statement->stmts[0] instanceof Node\Stmt\Expression
            && $statement->stmts[0]->expr instanceof Node\Expr\Throw_;
    }

    /** @param list<string> $variables */
    private static function captures(Node\Expr\Closure $closure, array $variables): bool
    {
        foreach ($closure->uses as $use) {
            $key = array_search(self::variable($use->var), $variables, true);
            if ($use->byRef || $key === false) { return false; }
            unset($variables[$key]);
        }

        return $variables === [];
    }

    /** Reject extra uses, indirect writes and nonlocal transfers of control.
     * @param list<Node\Stmt> $body
     * @param array<string,int> $remaining
     */
    private static function onlyUses(array $body, array $remaining): bool
    {
        $invalid = (new NodeFinder)->findFirst($body, static function (Node $node) use (&$remaining): bool {
            if ($node instanceof Node\Expr\Variable) {
                if (! is_string($node->name)) { return true; }
                if (isset($remaining[$node->name])) { --$remaining[$node->name]; }
            }

            return $node instanceof Node\Stmt\Goto_ || $node instanceof Node\Expr\Yield_ || $node instanceof Node\Expr\YieldFrom
                || $node instanceof Node\Expr\AssignRef;
        });

        return $invalid === null && array_filter($remaining) === [];
    }

    private static function indexed(Node\Expr $value, string $array, string $key): bool
    {
        return $value instanceof Node\Expr\ArrayDimFetch && self::variable($value->var) === $array && self::variable($value->dim) === $key;
    }

    private static function assignment(?Node $statement): ?Node\Expr\Assign
    {
        return $statement instanceof Node\Stmt\Expression && $statement->expr instanceof Node\Expr\Assign ? $statement->expr : null;
    }

    private static function loopVariable(?Node $loop): ?string
    {
        return $loop instanceof Node\Stmt\Foreach_ && ! $loop->byRef && $loop->keyVar === null ? self::variable($loop->valueVar) : null;
    }

    private static function variable(?Node $node): ?string
    {
        return $node instanceof Node\Expr\Variable && is_string($node->name) ? $node->name : null;
    }

    private static function named(Node\Expr\CallLike $call, string $name): bool
    {
        return $call->name instanceof Node\Identifier && strcasecmp($call->name->toString(), $name) === 0;
    }

    private static function positional(Node\Expr\CallLike $call, int $count): bool
    {
        foreach ($call->args as $arg) {
            if (! $arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef) { return false; }
        }

        return count($call->args) === $count;
    }
}
