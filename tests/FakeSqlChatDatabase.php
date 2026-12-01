<?php

declare(strict_types=1);

namespace OCA\EvaAi\Tests;

use OCP\DB\IResult;
use OCP\DB\QueryBuilder\ICompositeExpression;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IParameter;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\QueryBuilder\IQueryFunction;
use OCP\IDBConnection;

/**
 * In-memory stand-in for the encrypted chat SQL tables.
 *
 * EncryptedChatRepository is final, so PHPUnit cannot double it. This harness
 * backs a REAL EncryptedChatRepository with a small in-memory query engine:
 * every fluent QueryBuilder call is recorded and evaluated against PHP arrays,
 * which keeps the repository's real encryption, transaction and diff logic
 * under test without a database server.
 */
final class FakeSqlChatDatabase {
	/** @var array<string,list<array<string,mixed>>> */
	public array $tables = [
		'eva_ai_chats' => [],
		'eva_ai_chat_messages' => [],
		'eva_ai_chat_migrations' => [],
	];

	private ?array $transactionSnapshot = null;

	/** @var \Closure(class-string):object */
	private \Closure $createMock;

	/** @param callable(class-string):object $createMock */
	public function __construct(callable $createMock) {
		$this->createMock = \Closure::fromCallable($createMock);
	}

	public function connection(): IDBConnection {
		$db = ($this->createMock)(IDBConnection::class);
		$db->method('getQueryBuilder')->willReturnCallback(fn(): IQueryBuilder => $this->newQuery());
		$db->method('insertIgnoreConflict')->willReturnCallback(function (string $table, array $values): int {
			foreach ($this->tables[$table] ?? [] as $row) {
				if ($this->sameKey($table, $row, $values)) {
					return 0;
				}
			}
			$this->tables[$table][] = $values;
			return 1;
		});
		$db->method('beginTransaction')->willReturnCallback(function (): void {
			$this->transactionSnapshot = $this->tables;
		});
		$db->method('commit')->willReturnCallback(function (): void {
			$this->transactionSnapshot = null;
		});
		$db->method('rollBack')->willReturnCallback(function (): void {
			if ($this->transactionSnapshot !== null) {
				$this->tables = $this->transactionSnapshot;
				$this->transactionSnapshot = null;
			}
		});
		return $db;
	}

	/** @return list<array<string,mixed>> */
	public function rows(string $table): array {
		return $this->tables[$table] ?? [];
	}

	/** Unique-key columns per table, mirroring the SQL primary keys. */
	private function keyColumns(string $table): array {
		return match ($table) {
			'eva_ai_chats' => ['user_id', 'chat_id'],
			'eva_ai_chat_messages' => ['user_id', 'chat_id', 'message_index'],
			'eva_ai_chat_migrations' => ['user_id'],
			default => ['user_id'],
		};
	}

	private function sameKey(string $table, array $row, array $values): bool {
		foreach ($this->keyColumns($table) as $column) {
			if (($row[$column] ?? null) !== ($values[$column] ?? null)) {
				return false;
			}
		}
		return true;
	}

	private function newQuery(): IQueryBuilder {
		$q = [
			'type' => null, 'table' => null, 'alias' => null,
			'columns' => [], 'aliases' => [], 'joins' => [], 'wheres' => [],
			'orders' => [], 'sets' => [], 'values' => null,
			'limit' => null, 'offset' => 0,
		];
		$qb = ($this->createMock)(IQueryBuilder::class);

		$expr = ($this->createMock)(IExpressionBuilder::class);
		foreach (['eq', 'neq', 'lt', 'lte', 'gt', 'gte'] as $op) {
			$expr->method($op)->willReturnCallback(
				fn($x, $y = null, $type = null): string => $this->predicate($op, $x, $y)
			);
		}
		$expr->method('andX')->willReturnCallback(
			fn(...$parts): ICompositeExpression => new FakeSqlComposite('AND', $parts)
		);
		$expr->method('orX')->willReturnCallback(
			fn(...$parts): ICompositeExpression => new FakeSqlComposite('OR', $parts)
		);
		$qb->method('expr')->willReturn($expr);

		$qb->method('select')->willReturnCallback(function (...$columns) use ($qb, &$q): IQueryBuilder {
			$q['columns'] = array_merge($q['columns'], $columns);
			return $qb;
		});
		$qb->method('selectAlias')->willReturnCallback(function ($select, string $alias) use ($qb, &$q): IQueryBuilder {
			$q['aliases'][] = ['expr' => $select, 'alias' => $alias];
			return $qb;
		});
		$qb->method('from')->willReturnCallback(function ($from, $alias = null) use ($qb, &$q): IQueryBuilder {
			$q['table'] = (string)$from;
			$q['alias'] = is_string($alias) && $alias !== '' ? $alias : (string)$from;
			return $qb;
		});
		$qb->method('leftJoin')->willReturnCallback(function ($fromAlias, $join, $alias, $condition = null) use ($qb, &$q): IQueryBuilder {
			$q['joins'][] = ['alias' => (string)$alias, 'table' => (string)$join, 'condition' => $condition];
			return $qb;
		});
		$qb->method('where')->willReturnCallback(function (...$predicates) use ($qb, &$q): IQueryBuilder {
			foreach ($predicates as $predicate) {
				$q['wheres'][] = $this->decodePredicate($predicate);
			}
			return $qb;
		});
		$qb->method('andWhere')->willReturnCallback(function (...$predicates) use ($qb, &$q): IQueryBuilder {
			foreach ($predicates as $predicate) {
				$q['wheres'][] = $this->decodePredicate($predicate);
			}
			return $qb;
		});
		$order = function ($sort, $direction) use ($qb, &$q): IQueryBuilder {
			$dir = 'ASC';
			if ($direction !== null) {
				$dir = strtoupper((string)($direction instanceof \UnitEnum ? $direction->value : $direction));
			}
			$q['orders'][] = ['column' => (string)$sort, 'direction' => $dir === 'DESC' ? 'DESC' : 'ASC'];
			return $qb;
		};
		$qb->method('orderBy')->willReturnCallback($order);
		$qb->method('addOrderBy')->willReturnCallback($order);
		$qb->method('setMaxResults')->willReturnCallback(function ($limit) use ($qb, &$q): IQueryBuilder {
			$q['limit'] = $limit === null ? null : (int)$limit;
			return $qb;
		});
		$qb->method('setFirstResult')->willReturnCallback(function ($offset) use ($qb, &$q): IQueryBuilder {
			$q['offset'] = (int)$offset;
			return $qb;
		});
		$qb->method('update')->willReturnCallback(function ($table) use ($qb, &$q): IQueryBuilder {
			$q['type'] = 'update';
			$q['table'] = (string)$table;
			return $qb;
		});
		$qb->method('delete')->willReturnCallback(function ($table = null) use ($qb, &$q): IQueryBuilder {
			$q['type'] = 'delete';
			$q['table'] = (string)$table;
			return $qb;
		});
		$qb->method('insert')->willReturnCallback(function ($table) use ($qb, &$q): IQueryBuilder {
			$q['type'] = 'insert';
			$q['table'] = (string)$table;
			return $qb;
		});
		$qb->method('set')->willReturnCallback(function ($key, $value) use ($qb, &$q): IQueryBuilder {
			$q['sets'][] = ['column' => (string)$key, 'value' => $this->resolveValue($value)];
			return $qb;
		});
		$qb->method('values')->willReturnCallback(function (array $values) use ($qb, &$q): IQueryBuilder {
			$q['values'] = [];
			foreach ($values as $key => $value) {
				$q['values'][$key] = $this->resolveValue($value);
			}
			return $qb;
		});
		$qb->method('createNamedParameter')->willReturnCallback(
			fn($value): IParameter => new FakeSqlParameter($value)
		);
		$qb->method('createFunction')->willReturnCallback(
			fn(string $call): IQueryFunction => new FakeSqlFunction($call)
		);
		$qb->method('executeQuery')->willReturnCallback(function () use (&$q): IResult {
			return $this->selectResult($q);
		});
		$qb->method('executeStatement')->willReturnCallback(function () use (&$q): int {
			return $this->mutate($q);
		});
		return $qb;
	}

	private function predicate(string $op, $x, $y): string {
		return (string)json_encode([
			'op' => $op,
			'left' => $this->column($x),
			'right' => $this->operand($y),
		]);
	}

	private function column($x): ?string {
		return is_string($x) ? $x : null;
	}

	private function operand($y): array {
		if ($y instanceof IParameter) {
			return ['value' => $y->value];
		}
		if (is_string($y)) {
			return ['column' => $y];
		}
		return ['value' => $y];
	}

	private function decodePredicate($predicate): array {
		if ($predicate instanceof FakeSqlComposite) {
			return [
				'type' => $predicate->getType(),
				'parts' => array_map(fn($part): array => $this->decodePredicate($part), $predicate->parts()),
			];
		}
		$decoded = json_decode((string)$predicate, true);
		return is_array($decoded) ? $decoded : ['op' => 'eq', 'left' => null, 'right' => ['value' => null]];
	}

	private function resolveValue($value) {
		return $value instanceof IParameter ? $value->value : $value;
	}

	/**
	 * Expand base rows through every LEFT JOIN. Each joined row is a map of
	 * table alias to column map; an unmatched LEFT JOIN yields an empty column
	 * map so its columns resolve to NULL like SQL.
	 *
	 * @return list<array<string,array<string,mixed>>>
	 */
	private function joinRows(array $q): array {
		$baseAlias = (string)$q['alias'];
		$out = [];
		foreach ($this->tables[$q['table']] ?? [] as $base) {
			$rows = [[$baseAlias => $base]];
			foreach ($q['joins'] as $join) {
				$next = [];
				foreach ($rows as $joined) {
					$matched = false;
					foreach ($this->tables[$join['table']] ?? [] as $candidate) {
						$probe = $joined + [$join['alias'] => $candidate];
						if ($this->evalNode($this->decodePredicate($join['condition']), $probe, $baseAlias)) {
							$next[] = $probe;
							$matched = true;
						}
					}
					if (!$matched) {
						$next[] = $joined + [$join['alias'] => []];
					}
				}
				$rows = $next;
			}
			foreach ($rows as $joined) {
				$out[] = $joined;
			}
		}
		return $out;
	}

	private function evalNode(array $node, array $joined, string $baseAlias): bool {
		if (isset($node['type'])) {
			$results = array_map(fn(array $part): bool => $this->evalNode($part, $joined, $baseAlias), $node['parts'] ?? []);
			return $node['type'] === 'OR' ? in_array(true, $results, true) : !in_array(false, $results, true);
		}
		$op = strtolower((string)($node['op'] ?? 'eq'));
		$left = $this->resolveColumn($node['left'] ?? null, $joined, $baseAlias);
		$right = $node['right'] ?? ['value' => null];
		$rightValue = array_key_exists('column', $right)
			? $this->resolveColumn($right['column'], $joined, $baseAlias)
			: ($right['value'] ?? null);
		return match ($op) {
			'eq' => $left == $rightValue,
			'neq' => $left != $rightValue,
			'lt' => $left < $rightValue,
			'lte' => $left <= $rightValue,
			'gt' => $left > $rightValue,
			'gte' => $left >= $rightValue,
			default => true,
		};
	}

	private function resolveColumn($column, array $joined, string $baseAlias) {
		if (!is_string($column) || $column === '') {
			return null;
		}
		if (str_contains($column, '.')) {
			[$alias, $name] = explode('.', $column, 2);
			return $joined[$alias][$name] ?? null;
		}
		// Bare columns resolve against the base table first, then any joined
		// alias that carries them (single-table queries have one alias anyway).
		if (isset($joined[$baseAlias]) && is_array($joined[$baseAlias]) && array_key_exists($column, $joined[$baseAlias])) {
			return $joined[$baseAlias][$column];
		}
		foreach ($joined as $row) {
			if (is_array($row) && array_key_exists($column, $row)) {
				return $row[$column];
			}
		}
		return null;
	}

	private function filterRows(array $q): array {
		$baseAlias = (string)$q['alias'];
		$rows = [];
		foreach ($this->joinRows($q) as $joined) {
			$keep = true;
			foreach ($q['wheres'] as $predicate) {
				if (!$this->evalNode($predicate, $joined, $baseAlias)) {
					$keep = false;
					break;
				}
			}
			if ($keep) {
				$rows[] = $joined;
			}
		}
		return $rows;
	}

	private function sortRows(array $rows, array $orders, string $baseAlias): array {
		foreach (array_reverse($orders) as $order) {
			$column = $order['column'];
			$direction = $order['direction'];
			usort($rows, function (array $a, array $b) use ($column, $direction, $baseAlias): int {
				$av = $this->resolveColumn($column, $a, $baseAlias);
				$bv = $this->resolveColumn($column, $b, $baseAlias);
				$cmp = $av <=> $bv;
				return $direction === 'DESC' ? -$cmp : $cmp;
			});
		}
		return $rows;
	}

	private function selectResult(array $q): IResult {
		$baseAlias = (string)$q['alias'];
		$rows = $this->filterRows($q);
		$rows = $this->sortRows($rows, $q['orders'], $baseAlias);

		$out = [];
		$countAlias = null;
		foreach ($q['aliases'] as $aliasSpec) {
			$function = (string)$aliasSpec['expr'];
			if (stripos($function, 'COUNT') !== false) {
				$countAlias = $aliasSpec['alias'];
			}
		}
		if ($countAlias !== null) {
			$out[] = [$countAlias => count($rows)];
		} else {
			$offset = max(0, (int)$q['offset']);
			$limited = $q['limit'] === null ? $rows : array_slice($rows, $offset, (int)$q['limit']);
			foreach ($limited as $joined) {
				$row = [];
				foreach ($q['columns'] as $column) {
					$name = (string)$column;
					if ($name === '*') {
						$row = array_merge($row, $joined[$baseAlias] ?? []);
						continue;
					}
					$key = str_contains($name, '.') ? substr($name, strrpos($name, '.') + 1) : $name;
					$row[$key] = $this->resolveColumn($name, $joined, $baseAlias);
				}
				$out[] = $row;
			}
		}

		$result = ($this->createMock)(IResult::class);
		$position = 0;
		$result->method('fetch')->willReturnCallback(function () use (&$position, $out) {
			return $out[$position++] ?? false;
		});
		$result->method('fetchOne')->willReturnCallback(function () use (&$position, $out) {
			$row = $out[$position++] ?? false;
			return $row === false ? false : reset($row);
		});
		$result->method('fetchAll')->willReturnCallback(function () use (&$position, $out): array {
			$rest = array_slice($out, $position);
			$position = count($out);
			return $rest;
		});
		$result->method('closeCursor')->willReturn(true);
		$result->method('rowCount')->willReturn(count($out));
		return $result;
	}

	private function mutate(array $q): int {
		$baseAlias = (string)$q['alias'];
		$affected = 0;
		if ($q['type'] === 'insert') {
			$this->tables[$q['table']][] = $q['values'] ?? [];
			return 1;
		}
		foreach ($this->tables[$q['table']] ?? [] as $index => $row) {
			$joined = [$baseAlias => $row];
			$keep = true;
			foreach ($q['wheres'] as $predicate) {
				if (!$this->evalNode($predicate, $joined, $baseAlias)) {
					$keep = false;
					break;
				}
			}
			if (!$keep) {
				continue;
			}
			if ($q['type'] === 'update') {
				foreach ($q['sets'] as $set) {
					$this->tables[$q['table']][$index][$set['column']] = $set['value'];
				}
			} elseif ($q['type'] === 'delete') {
				unset($this->tables[$q['table']][$index]);
			}
			$affected++;
		}
		if ($q['type'] === 'delete') {
			$this->tables[$q['table']] = array_values($this->tables[$q['table']]);
		}
		return $affected;
	}
}

final class FakeSqlParameter implements IParameter {
	public function __construct(public readonly mixed $value) {}

	public function __toString() {
		return is_scalar($this->value) ? (string)$this->value : '';
	}
}

final class FakeSqlFunction implements IQueryFunction {
	public function __construct(private readonly string $call) {}

	public function __toString() {
		return $this->call;
	}
}

final class FakeSqlComposite implements ICompositeExpression {
	/** @param list<mixed> $parts */
	public function __construct(private readonly string $type, private array $parts) {}

	public function addMultiple(array $parts = []): ICompositeExpression {
		$this->parts = array_merge($this->parts, array_values($parts));
		return $this;
	}

	public function add($part): ICompositeExpression {
		$this->parts[] = $part;
		return $this;
	}

	public function count(): int {
		return count($this->parts);
	}

	public function getType(): string {
		return $this->type;
	}

	/** @return list<mixed> */
	public function parts(): array {
		return $this->parts;
	}
}
