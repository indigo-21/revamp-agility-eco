<?php

namespace Tests\Feature\Sync;

use App\Services\Sync\StatementParser;
use App\Services\Sync\UnsupportedStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsSyncStatements;
use Tests\TestCase;

class StatementParserTest extends TestCase
{
    use BuildsSyncStatements;

    public function test_app_insert(): void
    {
        $parsed = (new StatementParser)->parse($this->appSql(self::SQL_QUEUED_SMS, [7, 0, '2026-01-01 10:00:00', null]));

        $this->assertSame(['insert', 'queued_sms'], [$parsed->operation, $parsed->table]);
        $this->assertSame(['job_id' => 7, 'is_sent' => 0, 'created_at' => '2026-01-01 10:00:00', 'updated_at' => null], $parsed->values);
    }

    public function test_app_job_updates(): void
    {
        $parser = new StatementParser;

        $noShow = $parser->parse($this->appSql(self::SQL_NO_SHOW, ['1', '2026-01-01 10:00:00', '%AES001%']));
        $this->assertSame(['update', 'jobs', 'job_number', '%AES001%', true], [$noShow->operation, $noShow->table, $noShow->keyColumn, $noShow->key, $noShow->openOnly]);
        $this->assertSame(['job_status_id' => '1', 'last_update' => '2026-01-01 10:00:00'], $noShow->values);
        $this->assertSame(['max_noshow'], $noShow->increments);

        $done = $parser->parse($this->appSql(self::SQL_SURVEY_DONE, [3, 2, 'a', null, '', 'b', 'c', 41]));
        $this->assertSame(['id', 41, false], [$done->keyColumn, $done->key, $done->openOnly]);
        $this->assertNull($done->values['close_date']);
        $this->assertSame('', $done->values['job_remediation_type']);
    }

    public function test_awkward_text_survives_exactly(): void
    {
        $comment = "It's a \\ test? \\' ; DROP TABLE users; --\nsecond line \"quoted\" é \\";

        $parsed = (new StatementParser)->parse($this->appSql(self::SQL_BOOKING, ['AES001', 'Booked', 1, 2, 'd', $comment, 'd', 'd']));

        $this->assertSame($comment, $parsed->values['booking_notes']);
    }

    public static function rejected(): array
    {
        $ok = "UPDATE jobs SET job_status_id = 1 WHERE job_number LIKE 'A'";

        return array_map(fn ($sql) => [$sql], [
            'two statements' => "{$ok}; DELETE FROM users",
            'trailing text' => "{$ok} LIMIT 1",
            'or true' => "{$ok} OR 1=1",
            'other condition' => "{$ok} AND job_status_id IN (1, 2, 25, 3)",
            'comment' => "{$ok} -- x",
            'subquery' => 'UPDATE jobs SET job_status_id = (SELECT 1) WHERE id = 1',
            'function' => 'INSERT INTO queued_sms (job_id) VALUES (SLEEP(5))',
            'two rows' => 'INSERT INTO queued_sms (job_id) VALUES (1), (2)',
            'count mismatch' => 'INSERT INTO queued_sms (job_id, is_sent) VALUES (1)',
            'repeated column' => 'INSERT INTO queued_sms (job_id, job_id) VALUES (1, 2)',
            'repeated assignment' => 'UPDATE jobs SET job_status_id = 1, job_status_id = 2 WHERE id = 1',
            'on duplicate' => 'INSERT INTO users (id) VALUES (1) ON DUPLICATE KEY UPDATE id = 2',
            'drop' => 'DROP TABLE users',
            'delete' => 'DELETE FROM users WHERE id = 1',
            'select' => 'SELECT * FROM users',
            'unterminated' => "UPDATE jobs SET job_status_id = 1 WHERE job_number LIKE 'A",
            'step two' => 'UPDATE jobs SET max_noshow = max_noshow + 2 WHERE id = 1',
            'other column' => 'UPDATE jobs SET max_noshow = client_id + 1 WHERE id = 1',
            'no where' => 'UPDATE jobs SET job_status_id = 1',
            'backtick' => 'UPDATE `jobs` SET job_status_id = 1 WHERE id = 1',
            'empty' => '',
        ]);
    }

    #[DataProvider('rejected')]
    public function test_anything_else_is_rejected_without_echoing_it(string $sql): void
    {
        try {
            (new StatementParser)->parse($sql);
            $this->fail('Parsed: '.$sql);
        } catch (UnsupportedStatement $e) {
            $this->assertStringNotContainsString('users', $e->getMessage());
        }
    }
}
