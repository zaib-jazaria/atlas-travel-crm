<?php

namespace App\Services\Assistant;

use InvalidArgumentException;
use ReflectionObject;
use sad_spirit\pg_builder\Lexer;
use sad_spirit\pg_builder\Node;
use sad_spirit\pg_builder\NodeList;
use sad_spirit\pg_builder\nodes\ColumnReference;
use sad_spirit\pg_builder\nodes\CommonTableExpression;
use sad_spirit\pg_builder\nodes\expressions\NamedParameter;
use sad_spirit\pg_builder\nodes\expressions\OperatorExpression;
use sad_spirit\pg_builder\nodes\expressions\SQLValueFunction;
use sad_spirit\pg_builder\nodes\expressions\StringConstant;
use sad_spirit\pg_builder\nodes\expressions\SystemFunctionCall;
use sad_spirit\pg_builder\nodes\FunctionCall;
use sad_spirit\pg_builder\nodes\Identifier;
use sad_spirit\pg_builder\nodes\range\FromElement;
use sad_spirit\pg_builder\nodes\range\JoinExpression;
use sad_spirit\pg_builder\nodes\range\RelationReference;
use sad_spirit\pg_builder\nodes\range\Subselect;
use sad_spirit\pg_builder\nodes\Star;
use sad_spirit\pg_builder\nodes\TypeName;
use sad_spirit\pg_builder\nodes\WithClause;
use sad_spirit\pg_builder\Parser;
use sad_spirit\pg_builder\Select;
use sad_spirit\pg_builder\SelectCommon;
use sad_spirit\pg_builder\SetOpSelect;
use sad_spirit\pg_builder\SqlBuilderWalker;
use SplObjectStorage;
use Throwable;

final class SqlReportValidator
{
    private const NODES = ['Select', 'SetOpSelect', 'Identifier', 'QualifiedName', 'ColumnReference', 'Star', 'TargetElement',
        'CommonTableExpression', 'WhereOrHavingClause', 'OrderByElement', 'TypeName', 'IntervalTypeName',
        'RelationReference', 'JoinExpression', 'Subselect', 'GroupByClause', 'NumericConstant', 'StringConstant',
        'KeywordConstant', 'LogicalExpression', 'NotExpression', 'OperatorExpression', 'FunctionExpression', 'FunctionCall',
        'SystemFunctionCall', 'SQLValueFunction', 'ExtractExpression', 'TypecastExpression', 'ConstantTypecastExpression',
        'BetweenExpression', 'CaseExpression', 'WhenExpression', 'InExpression', 'IsExpression', 'IsDistinctFromExpression',
        'PatternMatchingExpression', 'NullIfExpression', 'SubselectExpression', 'NamedParameter'];

    /**
     * @param  array<string, array<string, mixed>>  $sources
     * @param  list<array{name: string, value: string|int|float|bool|null}>  $parameters
     * @return array{sql: string, bindings: array<string, mixed>, sources: list<string>}
     */
    public function validate(string $sql, array $parameters, array $sources): array
    {
        if (strlen($sql) > 16000 || count($parameters) > 50 || $sources === []) {
            throw new InvalidArgumentException('report_not_supported');
        }
        $sql = trim($sql);
        if (str_ends_with($sql, ';')) {
            $sql = substr($sql, 0, -1);
        }
        try {
            $statement = (new Parser(new Lexer))->parseStatement($sql);
        } catch (Throwable) {
            throw new InvalidArgumentException('invalid_sql');
        }
        if (! $statement instanceof Select && ! $statement instanceof SetOpSelect) {
            throw new InvalidArgumentException('select_only');
        }
        $nodes = [];
        $this->collect($statement, $nodes, new SplObjectStorage);
        $ctes = [];
        foreach ($nodes as $node) {
            if ($node instanceof CommonTableExpression) {
                $name = $node->alias->value;
                if (isset($sources[$name]) || preg_match('/^(?:pg_|sql_|__atlas_|travel_|finance_|hr_|users_|settings_|marketing_)/i', $name) || isset($ctes[$name])) {
                    throw new InvalidArgumentException('reserved_source');
                }
                $ctes[$name] = $node;
            }
        }
        $used = [];
        $requiredParameters = [];
        foreach ($nodes as $node) {
            $short = (new ReflectionObject($node))->getShortName();
            if (! $node instanceof NodeList && ! in_array($short, self::NODES, true)) {
                throw new InvalidArgumentException('unsupported_construct');
            }
            if ($node instanceof SelectCommon && (count($node->locking) > 0 || $node->limitWithTies)) {
                throw new InvalidArgumentException('locking_not_allowed');
            }
            if ($node instanceof WithClause && $node->recursive) {
                throw new InvalidArgumentException('recursive_not_allowed');
            }
            if ($node instanceof RelationReference) {
                $name = $node->name;
                if ($name->schema !== null || $name->catalog !== null || $node->inherit !== null) {
                    throw new InvalidArgumentException('qualified_source');
                }
                $relation = $name->relation->value;
                if (isset($sources[$relation])) {
                    $used[$relation] = true;
                } elseif (! isset($ctes[$relation]) || ! $this->visibleCte($node, $ctes[$relation])) {
                    throw new InvalidArgumentException('source_not_allowed');
                }
            }
            if ($node instanceof ColumnReference) {
                $this->validateColumn($node, $sources, $ctes);
            }
            if ($node instanceof FunctionCall) {
                if ($node->name->catalog !== null || ($node->name->schema !== null && $node->name->schema->value !== 'pg_catalog')
                    || ! in_array($node->name->relation->value, ['count', 'sum', 'avg', 'min', 'max', 'round', 'abs', 'ceil', 'floor', 'lower', 'upper', 'length', 'char_length', 'date_trunc', 'date_part', 'to_char', 'make_date'], true)) {
                    throw new InvalidArgumentException('function_not_allowed');
                }
            }
            if ($node instanceof SystemFunctionCall && ! in_array($node->name->value, ['coalesce', 'greatest', 'least'], true)) {
                throw new InvalidArgumentException('function_not_allowed');
            }
            if ($node instanceof SQLValueFunction && ! in_array($node->name->value, ['current_date', 'current_timestamp', 'localtimestamp'], true)) {
                throw new InvalidArgumentException('function_not_allowed');
            }
            if ($node instanceof OperatorExpression && (! is_string($node->operator) || ! in_array($node->operator, ['+', '-', '*', '/', '%', '=', '<>', '!=', '<', '>', '<=', '>=', '||'], true))) {
                throw new InvalidArgumentException('operator_not_allowed');
            }
            if ($node instanceof TypeName && ($node->name->catalog !== null || ($node->name->schema !== null && $node->name->schema->value !== 'pg_catalog')
                || $node->setOf || $node->bounds !== [] || ! in_array($node->name->relation->value, ['text', 'varchar', 'bpchar', 'numeric', 'decimal', 'int2', 'int4', 'int8', 'integer', 'bigint', 'smallint', 'float4', 'float8', 'date', 'timestamp', 'timestamptz', 'interval', 'bool', 'boolean'], true))) {
                throw new InvalidArgumentException('cast_not_allowed');
            }
            if ($node instanceof StringConstant && strlen($node->value) > 2000) {
                throw new InvalidArgumentException('literal_too_large');
            }
            if ($node instanceof NamedParameter) {
                SqlReportCatalog::identifier($node->name);
                if (str_starts_with($node->name, '__atlas_')) {
                    throw new InvalidArgumentException('reserved_parameter');
                }
                $requiredParameters[$node->name] = true;
            }
        }
        if ($used === []) {
            throw new InvalidArgumentException('report_source_required');
        }
        $bindings = [];
        foreach ($parameters as $parameter) {
            if (! is_array($parameter) || ! is_string($parameter['name'] ?? null) || ! array_key_exists('value', $parameter)
                || (! is_scalar($parameter['value']) && $parameter['value'] !== null) || strlen((string) $parameter['value']) > 2000
                || array_key_exists($parameter['name'], $bindings) || ! isset($requiredParameters[$parameter['name']])) {
                throw new InvalidArgumentException('invalid_parameters');
            }
            $bindings[$parameter['name']] = $parameter['value'];
        }
        if (array_diff_key($requiredParameters, $bindings) !== []) {
            throw new InvalidArgumentException('missing_parameters');
        }
        $secureSources = [];
        foreach (array_keys($used) as $name) {
            $secureSources[] = SqlReportCatalog::quote($name).' AS MATERIALIZED ('.$sources[$name]['sql'].')';
            $bindings = [...$bindings, ...$sources[$name]['bindings']];
        }
        $canonical = $statement->dispatch(new SqlBuilderWalker);
        $limit = max(1, min(500, (int) config('sql_reporting.max_rows', 100))) + 1;

        return ['sql' => 'WITH '.implode(', ', $secureSources).' SELECT * FROM ('.$canonical.') AS "__atlas_report" LIMIT '.$limit,
            'bindings' => $bindings, 'sources' => array_keys($used)];
    }

    private function visibleCte(RelationReference $reference, CommonTableExpression $target): bool
    {
        $current = $reference->getParentNode();
        $containing = null;
        while ($current !== null) {
            if ($current instanceof CommonTableExpression) {
                $containing = $current;
            }
            if ($current instanceof WithClause) {
                foreach ($current as $cte) {
                    if ($cte === $containing) {
                        break;
                    }
                    if ($cte === $target) {
                        return true;
                    }
                }
            }
            if ($current instanceof SelectCommon) {
                foreach ($current->with as $cte) {
                    if ($cte === $containing) {
                        break;
                    }
                    if ($cte === $target) {
                        return true;
                    }
                }
            }
            $current = $current->getParentNode();
        }

        return false;
    }

    /** @param array<string, array<string, mixed>> $sources
     * @param  array<string, CommonTableExpression>  $ctes
     */
    private function validateColumn(ColumnReference $column, array $sources, array $ctes): void
    {
        if ($column->catalog !== null || $column->schema !== null) {
            throw new InvalidArgumentException('column_not_allowed');
        }
        $scope = $column->getParentNode();
        $outputAliasAllowed = false;
        while ($scope !== null) {
            $short = (new ReflectionObject($scope))->getShortName();
            $outputAliasAllowed = $outputAliasAllowed || in_array($short, ['OrderByElement', 'GroupByClause'], true);
            if ($scope instanceof SetOpSelect) {
                if ($column->relation === null && $column->column instanceof Identifier && in_array($column->column->value, $this->outputColumns($scope, $sources, $ctes), true)) {
                    return;
                }
                throw new InvalidArgumentException('column_not_allowed');
            }
            if ($scope instanceof Select) {
                $relations = $this->relations($scope, $sources, $ctes);
                $name = $column->column instanceof Identifier ? $column->column->value : null;
                if ($column->relation !== null) {
                    $alias = $column->relation->value;
                    if (isset($relations[$alias])) {
                        if ($name === null || in_array($name, $relations[$alias], true)) {
                            return;
                        }
                        throw new InvalidArgumentException('column_not_allowed');
                    }
                } else {
                    foreach ($relations as $fields) {
                        if ($name === null || in_array($name, $fields, true)) {
                            return;
                        }
                    }
                    if ($outputAliasAllowed) {
                        foreach ($scope->list as $target) {
                            if ($target->alias?->value === $name) {
                                return;
                            }
                        }
                    }
                }
                $outputAliasAllowed = false;
            }
            $scope = $scope->getParentNode();
        }
        throw new InvalidArgumentException('column_not_allowed');
    }

    /** @param array<string, array<string, mixed>> $sources
     * @param  array<string, CommonTableExpression>  $ctes
     * @return array<string, list<string>>
     */
    private function relations(Select $select, array $sources, array $ctes, int $depth = 0): array
    {
        $relations = [];
        foreach ($select->from as $from) {
            $relations = [...$relations, ...$this->fromColumns($from, $sources, $ctes, $depth + 1)];
        }

        return $relations;
    }

    /** @param array<string, array<string, mixed>> $sources
     * @param  array<string, CommonTableExpression>  $ctes
     * @return array<string, list<string>>
     */
    private function fromColumns(FromElement $from, array $sources, array $ctes, int $depth): array
    {
        if ($depth > 30) {
            throw new InvalidArgumentException('query_too_complex');
        }
        $alias = $from->tableAlias?->value;
        if ($from instanceof RelationReference) {
            $name = $from->name->relation->value;
            if (isset($sources[$name])) {
                $columns = array_column($sources[$name]['columns'], 'name');
            } elseif (isset($ctes[$name])) {
                $cte = $ctes[$name];
                $columns = count($cte->columnAliases) > 0
                    ? array_map(fn (Identifier $identifier): string => $identifier->value, iterator_to_array($cte->columnAliases))
                    : $this->outputColumns($cte->statement, $sources, $ctes, $depth + 1);
            } else {
                throw new InvalidArgumentException('source_not_allowed');
            }
            $alias ??= $name;
        } elseif ($from instanceof Subselect) {
            $columns = $this->outputColumns($from->query, $sources, $ctes, $depth + 1);
            $alias ??= 'derived_'.spl_object_id($from);
        } elseif ($from instanceof JoinExpression) {
            $relations = [...$this->fromColumns($from->left, $sources, $ctes, $depth + 1), ...$this->fromColumns($from->right, $sources, $ctes, $depth + 1)];
            if ($alias === null && $from->columnAliases === null) {
                return $relations;
            }
            $columns = array_merge(...array_values($relations));
            $alias ??= 'join_'.spl_object_id($from);
        } else {
            throw new InvalidArgumentException('unsupported_source');
        }
        if ($from->columnAliases !== null && count($from->columnAliases) > 0) {
            $renamed = array_map(fn (Identifier $identifier): string => $identifier->value, iterator_to_array($from->columnAliases));
            $columns = [...$renamed, ...array_slice($columns, count($renamed))];
        }

        return [$alias => $columns];
    }

    /** @param array<string, array<string, mixed>> $sources
     * @param  array<string, CommonTableExpression>  $ctes
     * @return list<string>
     */
    private function outputColumns(Node $statement, array $sources, array $ctes, int $depth = 0): array
    {
        if ($depth > 30) {
            throw new InvalidArgumentException('query_too_complex');
        }
        if ($statement instanceof SetOpSelect) {
            return $this->outputColumns($statement->left, $sources, $ctes, $depth + 1);
        }
        if (! $statement instanceof Select) {
            throw new InvalidArgumentException('select_only');
        }
        $output = [];
        foreach ($statement->list as $target) {
            if ($target->alias !== null) {
                $output[] = $target->alias->value;
            } elseif ($target->expression instanceof ColumnReference && $target->expression->column instanceof Identifier) {
                $output[] = $target->expression->column->value;
            } elseif ($target->expression instanceof Star || ($target->expression instanceof ColumnReference && $target->expression->column instanceof Star)) {
                $relations = $this->relations($statement, $sources, $ctes, $depth + 1);
                $output = [...$output, ...array_merge(...array_values($relations))];
            }
        }

        return $output;
    }

    /** @param list<Node> $nodes */
    private function collect(Node $node, array &$nodes, SplObjectStorage $seen, int $depth = 0): void
    {
        if ($depth > 50 || count($nodes) > 2000) {
            throw new InvalidArgumentException('query_too_complex');
        }
        if ($seen->offsetExists($node)) {
            return;
        }
        $seen->offsetSet($node);
        $nodes[] = $node;
        if ($node instanceof NodeList) {
            foreach ($node as $child) {
                $this->collect($child, $nodes, $seen, $depth + 1);
            }
        }
        // pg_builder 3.3 stores semantic children in p_* properties; parent/parser links are never followed.
        foreach ((new ReflectionObject($node))->getProperties() as $property) {
            if (! $property->isStatic() && str_starts_with($property->getName(), 'p_') && $property->isInitialized($node)) {
                $child = $property->getValue($node);
                if ($child instanceof Node) {
                    $this->collect($child, $nodes, $seen, $depth + 1);
                }
            }
        }
    }
}
