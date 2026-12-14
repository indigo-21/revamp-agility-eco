<?php

namespace App\Services\Sync;

/**
 * Reads the few statement forms the mobile app writes. Nothing it returns is
 * ever run as SQL: only table and column names (checked by the applier) and
 * values (bound as parameters).
 */
class StatementParser
{
    /** Strings use SQLite quoting: '' is the only escape, a backslash is just a backslash. */
    private const TOKEN = "/\G\s*(?:('(?:[^']++|'')*+')|(-?\d+(?:\.\d+)?)|([A-Za-z_][A-Za-z0-9_]*)|([(),=+]))/";

    /** @var list<array{0: 'string'|'number'|'word'|'symbol', 1: string}> */
    private array $tokens = [];

    private int $position = 0;

    public function parse(string $sql): ParsedStatement
    {
        $this->tokenize($sql);
        $this->position = 0;

        $statement = match (strtoupper($this->word())) {
            'INSERT' => $this->insert(),
            'UPDATE' => $this->update(),
            default => $this->reject('not an insert or update'),
        };

        if ($this->position !== count($this->tokens)) {
            $this->reject('text after the statement');
        }

        return $statement;
    }

    private function insert(): ParsedStatement
    {
        $this->keyword('INTO');
        $table = $this->word();

        $columns = $this->list(fn () => $this->word());
        $this->keyword('VALUES');
        $values = $this->list(fn () => $this->literal());

        if (count($columns) !== count($values) || count(array_unique($columns)) !== count($columns)) {
            $this->reject('columns and values do not match');
        }

        return new ParsedStatement('insert', $table, array_combine($columns, $values));
    }

    private function update(): ParsedStatement
    {
        $table = $this->word();
        $this->keyword('SET');

        $values = [];
        $increments = [];
        $seen = [];

        do {
            $column = $this->word();
            if (isset($seen[$column])) {
                $this->reject('column set twice');
            }
            $seen[$column] = true;
            $this->symbol('=');

            // Only "col = col + 1".
            if (($this->tokens[$this->position][0] ?? null) === 'word' && strtoupper($this->tokens[$this->position][1]) !== 'NULL') {
                if ($this->word() !== $column) {
                    $this->reject('unsupported expression');
                }
                $this->symbol('+');
                if ($this->literal() !== 1) {
                    $this->reject('unsupported expression');
                }
                $increments[] = $column;
            } else {
                $values[$column] = $this->literal();
            }
        } while ($this->optionalSymbol(','));

        $this->keyword('WHERE');
        $keyColumn = $this->word();
        if (! $this->optionalSymbol('=')) {
            $this->keyword('LIKE');
        }
        $key = $this->literal();
        if (! is_string($key) && ! is_int($key)) {
            $this->reject('unsupported key');
        }

        return new ParsedStatement('update', $table, $values, $increments, $keyColumn, $key, $this->openCondition());
    }

    private function openCondition(): bool
    {
        if ($this->position === count($this->tokens)) {
            return false;
        }

        $this->keyword('AND');
        $this->keyword('job_status_id');
        $this->keyword('IN');

        if ($this->list(fn () => $this->literal()) !== [1, 2, 25]) {
            $this->reject('unsupported condition');
        }

        return true;
    }

    /** @return list<mixed> a parenthesised, comma separated list */
    private function list(\Closure $item): array
    {
        $this->symbol('(');
        $items = [];

        do {
            $items[] = $item();
        } while ($this->optionalSymbol(','));

        $this->symbol(')');

        return $items;
    }

    private function literal(): string|int|float|null
    {
        [$type, $text] = $this->next();

        return match (true) {
            $type === 'string' => str_replace("''", "'", substr($text, 1, -1)),
            $type === 'number' => str_contains($text, '.') ? (float) $text : (int) $text,
            $type === 'word' && strtoupper($text) === 'NULL' => null,
            default => $this->reject('value expected'),
        };
    }

    private function word(): string
    {
        [$type, $text] = $this->next();

        return $type === 'word' ? $text : $this->reject('name expected');
    }

    private function keyword(string $keyword): void
    {
        if (strcasecmp($this->word(), $keyword) !== 0) {
            $this->reject('unexpected word');
        }
    }

    private function symbol(string $symbol): void
    {
        if (! $this->optionalSymbol($symbol)) {
            $this->reject('unexpected syntax');
        }
    }

    private function optionalSymbol(string $symbol): bool
    {
        if (($this->tokens[$this->position] ?? null) !== ['symbol', $symbol]) {
            return false;
        }

        $this->position++;

        return true;
    }

    /** @return array{0: string, 1: string} */
    private function next(): array
    {
        return $this->tokens[$this->position++] ?? $this->reject('statement ends early');
    }

    private function tokenize(string $sql): void
    {
        $this->tokens = [];
        $sql = rtrim($sql);
        $offset = 0;

        while ($offset < strlen($sql)) {
            if (preg_match(self::TOKEN, $sql, $match, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                $this->reject('unreadable text');
            }

            $this->tokens[] = match (true) {
                $match[1] !== null => ['string', $match[1]],
                $match[2] !== null => ['number', $match[2]],
                $match[3] !== null => ['word', $match[3]],
                default => ['symbol', $match[4]],
            };
            $offset += strlen($match[0]);
        }
    }

    private function reject(string $reason): never
    {
        throw new UnsupportedStatement($reason);
    }
}
