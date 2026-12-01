<?php

namespace LudoTest\Database;

use Ludo\Database\Builders\Builder;
use Ludo\Database\Builders\JoinType;
use Ludo\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;

class BuilderTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        // stub for pure SQL-building tests; expectation tests switch to a mock via mockConnection()
        $this->db = $this->createStub(Connection::class);
        $this->configureConnection($this->db);
    }

    private function configureConnection(Connection $db): void
    {
        $db->method('quoteIdentifier')->willReturnCallback(fn($s) => "`$s`");
        $db->method('getTablePrefix')->willReturn('');
    }

    private function mockConnection(): void
    {
        $this->db = $this->createMock(Connection::class);
        $this->configureConnection($this->db);
    }

    private function builder(string $table = 'user', string $alias = ''): Builder
    {
        return new Builder($this->db, $table, $alias);
    }

    private function norm(string $sql): string
    {
        return trim(preg_replace('/\s+/', ' ', $sql));
    }

    public function testDefaultSelect(): void
    {
        $this->assertSame('SELECT user.* FROM `user` user', $this->norm($this->builder()->toSql()));
    }

    public function testWhereSqlAndBindings(): void
    {
        $this->mockConnection();
        $this->db->expects($this->once())->method('select')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT user.* FROM `user` user WHERE id = ?'),
                [5]
            )->willReturn([]);

        $this->builder()->where('id = ?', [5])->select();
    }

    public function testWhereReplacesPreviousConditionAndParams(): void
    {
        $this->mockConnection();
        $this->db->expects($this->once())->method('select')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT user.* FROM `user` user WHERE b = ?'),
                [2]
            )->willReturn([]);

        $this->builder()->where('a = ?', [1])->where('b = ?', [2])->select();
    }

    public function testHavingAppendsWithAnd(): void
    {
        $this->mockConnection();
        $this->db->expects($this->once())->method('select')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT user.* FROM `user` user GROUP BY val HAVING count(*) > ? AND sum(x) < ?'),
                [1, 9]
            )->willReturn([]);

        $this->builder()->groupBy('val')->having('count(*) > ?', [1])->having('sum(x) < ?', [9])->select();
    }

    public function testBindingOrderJoinWhereHaving(): void
    {
        $this->mockConnection();
        $this->db->expects($this->once())->method('select')
            ->with($this->anything(), [7, 5, 1])->willReturn([]);

        $this->builder()
            ->join('profile p', 'p.uid = user.id and p.t = ?', 'p.name', JoinType::Left, [7])
            ->where('user.id = ?', [5])
            ->groupBy('val')
            ->having('count(*) > ?', [1])
            ->select();
    }

    public function testJoinClauseAndAliasParsing(): void
    {
        // join fields replace the default '*', same semantics as the legacy builder
        $sql = $this->norm($this->builder()->leftJoin('profile as p', 'p.uid = user.id', 'p.name')->toSql());
        $this->assertSame('SELECT p.name FROM `user` user LEFT JOIN `profile` p ON p.uid = user.id', $sql);
    }

    public function testJoinRejectsStringArgument(): void
    {
        $this->expectException(\TypeError::class);
        // (void) silences NoDiscard; the TypeError is still thrown during argument coercion
        (void)$this->builder()->join('profile p', 'p.uid = user.id', '', 'LEFT JOIN');
    }

    public function testChainMethodsDoNotMutateOriginal(): void
    {
        $base = $this->builder();
        $branchA = $base->where('a = ?', [1])->limit(1);
        $branchB = $base->where('b = ?', [2])->limit(2);

        $this->assertSame('SELECT user.* FROM `user` user', $this->norm($base->toSql()));
        $this->assertSame('SELECT user.* FROM `user` user WHERE a = ? LIMIT 1 OFFSET 0', $this->norm($branchA->toSql()));
        $this->assertSame('SELECT user.* FROM `user` user WHERE b = ? LIMIT 2 OFFSET 0', $this->norm($branchB->toSql()));
        $this->assertNotSame($base, $branchA);
    }

    public function testUserSqlMode(): void
    {
        $this->mockConnection();
        $b = $this->builder()->sql('SELECT 1 FROM dual WHERE x = ?', [3]);
        $this->assertSame('SELECT 1 FROM dual WHERE x = ?', $b->toSql());

        $this->db->expects($this->once())->method('select')
            ->with('SELECT 1 FROM dual WHERE x = ?', [3])->willReturn([]);
        $b->select();
    }

    public function testBareStarIsQualifiedWhenJoinedFieldsPresent(): void
    {
        $sql = $this->norm($this->builder()->join('profile p', 'p.uid = user.id', 'p.name')->setField('*')->toSql());
        $this->assertSame('SELECT p.name,user.* FROM `user` user INNER JOIN `profile` p ON p.uid = user.id', $sql);
    }

    public function testFetchAppliesLimitWithoutMutatingBuilder(): void
    {
        $this->mockConnection();
        $b = $this->builder()->where('id = ?', [1]);
        $this->db->expects($this->once())->method('selectOne')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT user.* FROM `user` user WHERE id = ? LIMIT 1 OFFSET 0'),
                [1]
            )->willReturn(['id' => 1]);

        $this->assertSame(['id' => 1], $b->fetch());
        $this->assertSame('SELECT user.* FROM `user` user WHERE id = ?', $this->norm($b->toSql()));
    }

    public function testFetchPreservesCallerOffset(): void
    {
        $this->mockConnection();
        // fetch() forces one row but must keep the offset set by the caller
        $b = $this->builder()->orderBy('id')->limit(5, 10);
        $this->db->expects($this->once())->method('selectOne')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT user.* FROM `user` user ORDER BY id LIMIT 1 OFFSET 10'),
                []
            )->willReturn(['id' => 11]);

        $this->assertSame(['id' => 11], $b->fetch());
        $this->assertSame('SELECT user.* FROM `user` user ORDER BY id LIMIT 5 OFFSET 10', $this->norm($b->toSql()));
    }

    public function testRecordsCountDoesNotMutateBuilder(): void
    {
        $this->mockConnection();
        $b = $this->builder()->where('val > ?', [10]);
        $this->db->expects($this->once())->method('selectColumn')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT count(*) FROM `user` user WHERE val > ?'),
                [10]
            )->willReturn(3);

        $this->assertSame(3, $b->recordsCount());
        $this->assertSame('SELECT user.* FROM `user` user WHERE val > ?', $this->norm($b->toSql()));
    }

    public function testRecordsCountReplacesJoinedFields(): void
    {
        $this->mockConnection();
        // join fields must not precede count(*), otherwise fetchColumn() returns the related column
        $this->db->expects($this->once())->method('selectColumn')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT count(*) FROM `user` user INNER JOIN `profile` p ON p.uid = user.id'),
                []
            )->willReturn(2);
        $b = $this->builder()->join('profile p', 'p.uid = user.id', 'p.name');
        $this->assertSame(2, $b->recordsCount());
    }

    public function testOnlyFieldReplacesJoinedFields(): void
    {
        $b = $this->builder()->join('profile p', 'p.uid = user.id', 'p.name');
        // setField appends: the joined field stays in front and shadows fetchColumn()
        $this->assertSame('SELECT p.name,title FROM `user` user INNER JOIN `profile` p ON p.uid = user.id', $this->norm($b->setField('title')->toSql()));
        // onlyField replaces: exactly one expression is selected
        $this->assertSame('SELECT title FROM `user` user INNER JOIN `profile` p ON p.uid = user.id', $this->norm($b->onlyField('title')->toSql()));
        // the original builder keeps its joined fields
        $this->assertSame('SELECT p.name FROM `user` user INNER JOIN `profile` p ON p.uid = user.id', $this->norm($b->toSql()));
    }

    public function testRecordsCountIgnoresLimitAndOrder(): void
    {
        $this->mockConnection();
        // pagination clauses belong to the list query; OFFSET past the end would make count return 0
        $this->db->expects($this->once())->method('selectColumn')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT count(*) FROM `user` user WHERE a = ?'),
                [1]
            )->willReturn(35);
        $b = $this->builder()->where('a = ?', [1])->orderBy('id desc')->limit(10, 20);
        $this->assertSame(35, $b->recordsCount());
        // the list query keeps its pagination
        $this->assertSame('SELECT user.* FROM `user` user WHERE a = ? ORDER BY id desc LIMIT 10 OFFSET 20', $this->norm($b->toSql()));
    }

    public function testRecordsCountWrapsGroupedQuery(): void
    {
        $this->mockConnection();
        // a grouped query yields one count per group; recordsCount must count the groups via a subquery
        $this->db->expects($this->once())->method('selectColumn')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT count(*) FROM (SELECT val FROM `user` user GROUP BY val HAVING count(*) > ? ) t'),
                [1]
            )->willReturn(3);
        $b = $this->builder()->groupBy('val')->having('count(*) > ?', [1]);
        $this->assertSame(3, $b->recordsCount());
    }

    public function testHavingWithoutGroupByKeepsSqlAndBindingsConsistent(): void
    {
        $this->mockConnection();
        // HAVING without GROUP BY must still be emitted, otherwise its params leak into a clause-less SQL (HY093)
        $this->db->expects($this->once())->method('selectColumn')
            ->with(
                $this->callback(fn($sql) => $this->norm($sql) === 'SELECT count(*) FROM `user` user HAVING count(*) > ?'),
                [1]
            )->willReturn(4);
        $this->assertSame(4, $this->builder()->field('count(*)')->having('count(*) > ?', [1])->fetchColumn());
    }

    /**
     * NoDiscard warnings are emitted at compile time and bypass set_error_handler(),
     * so the behavior is verified in a subprocess.
     */
    private function runPhp(string $code): string
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $setup = "require '$autoload';"
            . '$db = new Ludo\Database\Connection(new PDO("sqlite::memory:"));'
            . '$b = new Ludo\Database\Builders\Builder($db, "user");';
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($setup . $code) . ' 2>&1', $output);
        return implode("\n", $output);
    }

    public function testDiscardingChainResultWarns(): void
    {
        $out = $this->runPhp('$b->where("id = ?", [1]);');
        $this->assertStringContainsString('The return value of method', $out);
        $this->assertStringContainsString('where()', $out);
    }

    public function testDiscardingSqlResultWarns(): void
    {
        // both usages of sql() (setter and getter) must consume the return value
        $out = $this->runPhp('$b->sql("select 1"); $b->sql();');
        $this->assertStringContainsString('The return value of method', $out);
        $this->assertStringContainsString('sql()', $out);
    }

    public function testVoidCastAndConsumedChainDoNotWarn(): void
    {
        $out = $this->runPhp('(void)$b->where("id = ?", [1]); echo $b->where("id = ?", [1])->toSql();');
        $this->assertStringNotContainsString('The return value of method', $out);
    }

    public function testSqlGetterReturnsPreview(): void
    {
        $sql = $this->builder()->where('id = ?', [1])->sql();
        $this->assertSame('SELECT user.* FROM `user` user WHERE id = ?', $this->norm($sql));
    }

    public function testDistinctOrderGroupLimitCombination(): void
    {
        $sql = $this->norm(
            $this->builder()->distinct(true)->field('val')->groupBy('val')->orderBy('val DESC')->limit(5, 10)->toSql()
        );
        $this->assertSame('SELECT DISTINCT val FROM `user` user GROUP BY val ORDER BY val DESC LIMIT 5 OFFSET 10', $sql);
    }

    public function testInsertSqlBindingsAndLastId(): void
    {
        $this->mockConnection();
        $this->db->expects($this->once())->method('insert')
            ->with('INSERT INTO  `user` (`name`,`val`) values (?,?)', ['x', 1])->willReturn(true);
        $this->db->method('lastInsertId')->willReturn(42);

        $this->assertSame(42, $this->builder()->insert(['name' => 'x', 'val' => 1]));
        $this->assertSame(0, $this->builder()->insert([]));
    }

    public function testUpdateAndDeletePassThrough(): void
    {
        $this->mockConnection();
        $this->db->expects($this->once())->method('update')
            ->with('UPDATE `user` set  `val`=? WHERE id = ?', [9, 1])->willReturn(1);
        $this->assertSame(1, $this->builder()->update(['val' => 9], 'id = ?', [1]));
        $this->assertSame(0, $this->builder()->update([]));

        $this->db->expects($this->once())->method('delete')
            ->with('DELETE FROM `user` WHERE id = ?', [1])->willReturn(1);
        $this->assertSame(1, $this->builder()->delete('id = ?', '1'));
    }

    public function testExecPassThrough(): void
    {
        $this->mockConnection();
        $this->db->expects($this->once())->method('affectingStatement')
            ->with('UPDATE user SET val = 1', [])->willReturn(2);
        $this->assertSame(2, $this->builder()->exec('UPDATE user SET val = 1'));
    }

    public function testFetchAllUniqueUsesColumnMode(): void
    {
        $this->mockConnection();
        // fetch options are passed per query, the deprecated connection-level setters must not be touched
        $this->db->expects($this->never())->method('setFetchMode');
        $this->db->expects($this->never())->method('setFetchArgument');
        $this->db->expects($this->once())->method('select')
            ->with($this->anything(), $this->anything(), PDO::FETCH_COLUMN | PDO::FETCH_UNIQUE, 0)
            ->willReturn([]);
        $this->builder()->fetchAllUnique();
    }

    public function testFetchPassesModeToSelectOne(): void
    {
        $this->mockConnection();
        $this->db->expects($this->never())->method('setFetchMode');
        $this->db->expects($this->once())->method('selectOne')
            ->with($this->stringContains('LIMIT 1'), $this->anything(), PDO::FETCH_NUM)
            ->willReturn([0 => 'x']);
        $this->assertSame([0 => 'x'], $this->builder()->fetch(PDO::FETCH_NUM));
    }
}