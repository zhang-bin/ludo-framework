<?php

namespace LudoTest\Database;

use Ludo\Database\Connection;
use Ludo\Database\Dao;
use Ludo\Database\Builders\JoinType;
use Ludo\Support\ServiceProvider;
use PHPUnit\Framework\TestCase;
use PDO;
use Throwable;

class IntegrationDao extends Dao
{
}

class FetchClassRow
{
    public int $id;
    public string $name;
    public int $val;
}

/**
 * Integration tests against a real MySQL server (config/database.php, connection "mysql2").
 * Uses TEMPORARY tables so nothing persists. Skipped when the server is unreachable.
 */
class DaoIntegrationTest extends TestCase
{
    private static Connection $db;
    private IntegrationDao $dao;
    private IntegrationDao $bDao;

    public static function setUpBeforeClass(): void
    {
        try {
            self::$db = ServiceProvider::getInstance()->getDBHandler('mysql2');
            self::$db->statement('CREATE TEMPORARY TABLE it_a (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50), val INT)');
            self::$db->statement('CREATE TEMPORARY TABLE it_b (id INT AUTO_INCREMENT PRIMARY KEY, a_id INT, note VARCHAR(50))');
        } catch (Throwable $e) {
            self::markTestSkipped('MySQL unavailable: ' . $e->getMessage());
        }
    }

    protected function setUp(): void
    {
        self::$db->statement('TRUNCATE it_a');
        self::$db->statement('TRUNCATE it_b');
        $this->dao = new IntegrationDao('it_a', 'mysql2');
        $this->bDao = new IntegrationDao('it_b', 'mysql2');
    }

    private function seed(): void
    {
        $this->dao->batchInsert([
            ['name' => 'alice', 'val' => 10],
            ['name' => 'bob', 'val' => 20],
            ['name' => 'carol', 'val' => 30],
            ['name' => 'dave', 'val' => 40],
        ]);
    }

    public function testInsertFetchUpdateDelete(): void
    {
        $id = $this->dao->insert(['name' => 'alice', 'val' => 10]);
        $this->assertGreaterThan(0, $id);

        $row = $this->dao->fetch($id);
        $this->assertSame('alice', $row['name']);

        $this->assertSame(1, $this->dao->update($id, ['val' => 99]));
        $this->assertSame('99', (string)$this->dao->fetchColumn($id, 'val'));

        $this->assertSame(1, $this->dao->delete($id));
        $this->assertSame([], $this->dao->fetch($id));
    }

    public function testFindCountExistsAndAggregates(): void
    {
        $this->seed();
        $this->assertSame('bob', $this->dao->find('name = ?', ['bob'])['name']);
        $this->assertSame('carol', $this->dao->findColumn('val > ?', [25], 'name'));
        $this->assertSame(4, $this->dao->count());
        $this->assertSame(2, $this->dao->count('val > ?', [20]));
        $this->assertTrue($this->dao->exists('name = ?', ['dave']));
        $this->assertFalse($this->dao->exists('name = ?', ['nobody']));
        $this->assertSame(4, $this->dao->maxId());
        $this->assertCount(4, $this->dao->fetchAll());
        $this->assertCount(2, $this->dao->findAll(['val > ?', [20]]));
        // FETCH_COLUMN|FETCH_UNIQUE keys the result by the first column
        $this->assertSame(['alice' => 'alice', 'bob' => 'bob', 'carol' => 'carol', 'dave' => 'dave'], $this->dao->fetchAllUnique('name'));
        $this->assertSame(['1' => 'alice', '2' => 'bob', '3' => 'carol', '4' => 'dave'], $this->dao->findAllKvPair('', 'id,name'));
    }

    /**
     * Regression: count()'s third param used to be bool and produced count(DISTINCT 1);
     * it now takes the distinct field expression as string.
     */
    public function testCountDistinctFields(): void
    {
        $this->seed();
        $this->dao->insert(['name' => 'alice2', 'val' => 10]);
        $this->assertSame(5, $this->dao->count());
        $this->assertSame(4, $this->dao->count('', [], 'val'));
        $this->assertSame(2, $this->dao->count('val >= ?', [30], 'val'));
    }

    /**
     * Regression: fetch() reset the caller's offset to 0; it must only force LIMIT 1.
     */
    public function testFetchKeepsCallerOffset(): void
    {
        $this->seed();
        $row = $this->dao->tbl()->orderBy('id')->limit(1, 2)->fetch();
        $this->assertSame('carol', $row['name']);
    }

    /**
     * Regression: params of a previous query must not leak into the next one (HY093).
     */
    public function testParamsDoNotLeakBetweenQueries(): void
    {
        $this->seed();
        $this->dao->find('name = ?', ['alice']);
        $this->assertCount(4, $this->dao->fetchAll(10));
        $this->assertSame(4, $this->dao->count());
        $this->assertCount(4, $this->dao->findAll());
    }

    public function testBuilderBranchesAreIsolated(): void
    {
        $this->seed();
        $base = $this->dao->tbl()->where('val > ?', [15]);

        $this->assertCount(3, $base->fetchAll());
        $this->assertCount(1, $base->limit(1)->fetchAll());
        $this->assertCount(2, $base->limit(2)->fetchAll());
        // base itself is untouched by the branched limits
        $this->assertCount(3, $base->fetchAll());
        // dao-level queries are unaffected by tbl() chaining
        $this->assertCount(4, $this->dao->fetchAll());
    }

    public function testJoinWithBindings(): void
    {
        $this->seed();
        $this->bDao->batchInsert([['a_id' => 1, 'note' => 'n1'], ['a_id' => 2, 'note' => 'n2']]);

        $rows = $this->dao->tbl()
            ->join('it_b', 'it_b.a_id = it_a.id and it_b.note = ?', 'it_b.note', JoinType::Left, ['n2'])
            ->where('it_a.id = ?', [2])
            ->fetchAll();
        $this->assertCount(1, $rows);
        $this->assertSame('n2', $rows[0]['note']);
    }

    public function testHasAWithDefaultAndExplicitFields(): void
    {
        $this->seed();
        $this->bDao->insert(['a_id' => 1, 'note' => 'n1']);

        // default fields: bare '*' must be qualified, previously produced invalid "SELECT note,*"
        $row = $this->bDao->hasA('it_a', '', 'a_id')->fetch(1);
        $this->assertSame('n1', $row['note']);

        // legacy short-name join type still accepted
        $row = $this->bDao->hasA('it_a', '', 'a_id', 'left')->fetch(1);
        $this->assertSame('n1', $row['note']);

        // hasA returns a copy, the same dao can be reused for every variant
        $row = $this->bDao->hasA('it_a', 'it_a.name', 'a_id')->fetch(1, 'it_b.*, it_a.name');
        $this->assertSame('alice', $row['name']);
    }

    /**
     * Regression: single-column queries on a hasA() copy used setField(), which appends
     * after the joined fields, so fetchColumn() read the related table's column instead.
     */
    public function testSingleColumnQueriesOnHasACopy(): void
    {
        $this->seed();
        $this->bDao->batchInsert([['a_id' => 1, 'note' => 'n1'], ['a_id' => 2, 'note' => 'n2']]);
        $joined = $this->bDao->hasA('it_a', 'it_a.name', 'a_id');

        // must return it_b.note, not the joined it_a.name
        $this->assertSame('n1', $joined->fetchColumn(1, 'note'));
        $this->assertSame('n2', $joined->findColumn('it_b.id = ?', [2], 'note'));
        // exists() must evaluate count(*), and the join stays usable in the condition
        $this->assertTrue($joined->exists('it_a.name = ?', ['alice']));
        $this->assertFalse($joined->exists('it_a.name = ?', ['nobody']));
        // max(it_b.id) = 2, not it_a's 4; a bare id would be ambiguous after the join
        $this->assertSame(2, $joined->maxId());
        $this->assertSame(4, $this->dao->maxId());
        // the original dao is untouched
        $this->assertSame('n1', $this->bDao->fetchColumn(1, 'note'));
        $this->assertSame(2, $this->bDao->maxId());
    }

    /**
     * Regression: hasA() used to leave the JOIN and related fields on the same dao,
     * so a following fetchColumn() returned the related table's value, count() threw
     * TypeError, and joining the same alias again failed.
     */
    public function testHasAReturnsCopyWithoutPollutingDao(): void
    {
        $this->seed();
        $this->bDao->batchInsert([['a_id' => 1, 'note' => 'n1'], ['a_id' => 2, 'note' => 'n2']]);

        $joined = $this->bDao->hasA('it_a', 'it_a.name', 'a_id');
        $this->assertNotSame($this->bDao, $joined);
        $row = $joined->fetch(1, 'it_b.*, it_a.name');
        $this->assertSame('alice', $row['name']);

        // the original dao is untouched: base-table column, count and re-joining the same alias all work
        $this->assertSame('n1', $this->bDao->fetchColumn(1, 'note'));
        $this->assertSame(2, $this->bDao->count());
        $row = $this->bDao->hasA('it_a', 'it_a.name', 'a_id')->fetch(2, 'it_b.*, it_a.name');
        $this->assertSame('bob', $row['name']);
        // and the joined copy itself can be queried repeatedly
        $this->assertSame(2, $joined->count());
    }

    /**
     * Regression: HAVING without GROUP BY was dropped from the SQL but its params
     * were still bound, so the query failed with HY093.
     */
    public function testHavingWithoutGroupBy(): void
    {
        $this->seed();
        $count = $this->dao->tbl()->field('count(*)')->having('count(*) > ?', [1])->fetchColumn();
        $this->assertSame(4, $count);

        // where + having params keep placeholder order
        $count = $this->dao->tbl()->where('val > ?', [5])->field('count(*)')->having('count(*) > ?', [1])->fetchColumn();
        $this->assertSame(4, $count);

        // groupBy + having still works as before
        $rows = $this->dao->tbl()->field('val, count(*) as c')->groupBy('val')->having('c > ?', [0])->fetchAll();
        $this->assertCount(4, $rows);
    }

    /**
     * Regression: recordsCount() on a grouped query returned the first group's count
     * instead of the number of groups.
     */
    public function testRecordsCountCountsGroups(): void
    {
        $this->seed();
        $this->dao->insert(['name' => 'alice2', 'val' => 10]);
        // 5 rows but 4 distinct val groups
        $this->assertSame(4, $this->dao->tbl()->groupBy('val')->recordsCount());
        // having filters which groups are counted: only val=10 has 2 rows
        $this->assertSame(1, $this->dao->tbl()->groupBy('val')->having('count(*) > ?', [1])->recordsCount());
    }

    /**
     * Regression: recordsCount() inherited LIMIT/OFFSET from a paginated builder,
     * so reusing one builder for list + total returned 0 when OFFSET passed the end.
     */
    public function testRecordsCountOnPaginatedBuilder(): void
    {
        $this->seed();
        $b = $this->dao->tbl()->where('val > ?', [5])->orderBy('id desc');

        $page = $b->limit(2, 1)->fetchAll();
        $this->assertCount(2, $page);
        // same base builder, count must ignore the pagination branch and see all 4 rows
        $this->assertSame(4, $b->recordsCount());
        // and a count after an offset past the end still returns the full total
        $this->assertSame(4, $b->limit(10, 20)->recordsCount());
    }

    public function testTransactionCommitAndRollback(): void
    {
        $this->dao->beginTransaction();
        $this->dao->insert(['name' => 'eve', 'val' => 50]);
        $this->dao->rollback();
        $this->assertFalse($this->dao->exists('name = ?', ['eve']));

        $this->dao->beginTransaction();
        $id = $this->dao->insert(['name' => 'frank', 'val' => 60]);
        $this->dao->commit();
        $this->assertTrue($this->dao->exists('id = ?', [$id]));
    }

    public function testLastSqlReturnsExecutedStatement(): void
    {
        $this->seed();
        $this->dao->find('name = ?', ['alice']);
        $last = $this->dao->lastSql();
        $this->assertStringContainsString('WHERE name = ?', $last);

        $preview = $this->dao->lastSql($this->dao->tbl()->where('id = ?', [1]));
        $this->assertStringContainsString('WHERE id = ?', $preview);
    }

    public function testReadWriteSplitConnection(): void
    {
        $db = ServiceProvider::getInstance()->getDBHandler();
        // native prepares (PHP 8.1+ mysqlnd) return INT columns as native int
        $this->assertSame([['ok' => 1]], $db->select('SELECT 1 AS ok'));
        $this->assertTrue($db->statement('SELECT 1'));
    }

    public function testUpdateWhereAndDeleteWhere(): void
    {
        $this->seed();
        $this->assertSame(2, $this->dao->updateWhere(['val' => 0], 'val > ?', [20]));
        $this->assertSame(2, $this->dao->deleteWhere('val = ?', [0]));
        $this->assertSame(2, $this->dao->count());
    }

    /**
     * Regression: fetch options of a previous query must not leak into the next one.
     * Previously fetchAllUnique() left FETCH_COLUMN|FETCH_UNIQUE on the connection,
     * silently reshaping every following select()/selectOne().
     */
    public function testFetchOptionsDoNotLeakBetweenQueries(): void
    {
        $this->seed();
        $this->dao->fetchAllUnique('name');

        $rows = self::$db->select('SELECT id, name FROM it_a ORDER BY id');
        $this->assertCount(4, $rows);
        $this->assertSame('alice', $rows[0]['name']);

        $row = self::$db->selectOne('SELECT id, name FROM it_a ORDER BY id');
        $this->assertSame('alice', $row['name']);

        // and the dao keeps working after a column-mode query
        $this->assertCount(4, $this->dao->fetchAll());
    }

    public function testSelectWithFetchClass(): void
    {
        $this->seed();
        // connection level: class name as fetch argument, previously rejected by the ?int setter
        $rows = self::$db->select('SELECT id, name, val FROM it_a ORDER BY id', [], PDO::FETCH_CLASS, FetchClassRow::class);
        $this->assertCount(4, $rows);
        $this->assertInstanceOf(FetchClassRow::class, $rows[0]);
        $this->assertSame('alice', $rows[0]->name);
        $this->assertSame(10, $rows[0]->val);

        // builder level: same options flow through Builder::select()
        $rows = $this->dao->tbl()->where('name = ?', ['bob'])->select(PDO::FETCH_CLASS, FetchClassRow::class);
        $this->assertInstanceOf(FetchClassRow::class, $rows[0]);
        $this->assertSame('bob', $rows[0]->name);
    }

    public function testDeprecatedSettersProvideFallbackDefaults(): void
    {
        $this->seed();
        self::$db->setFetchMode(PDO::FETCH_NUM);
        try {
            // no explicit options: fall back to the deprecated connection default
            $rows = self::$db->select('SELECT name FROM it_a ORDER BY id LIMIT 1');
            $this->assertSame(['alice'], $rows[0]);
            $row = self::$db->selectOne('SELECT name FROM it_a ORDER BY id');
            $this->assertSame(['alice'], $row);

            // explicit per-query options win over the deprecated default, without overwriting it
            $rows = self::$db->select('SELECT name FROM it_a ORDER BY id LIMIT 1', [], PDO::FETCH_ASSOC);
            $this->assertSame(['name' => 'alice'], $rows[0]);
            $rows = self::$db->select('SELECT name FROM it_a ORDER BY id LIMIT 1');
            $this->assertSame(['alice'], $rows[0]);

            // fetch argument fallback still works (column mode needs the index)
            self::$db->setFetchMode(PDO::FETCH_COLUMN);
            self::$db->setFetchArgument(0);
            $this->assertSame(['alice', 'bob', 'carol', 'dave'], self::$db->select('SELECT name FROM it_a ORDER BY id'));
        } finally {
            self::$db->setFetchMode(PDO::FETCH_ASSOC);
            self::$db->setFetchArgument(null);
        }
    }
}