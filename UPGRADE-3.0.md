# 升级到 ludo/framework 3.0

3.0 是**不向下兼容**的大版本：要求 PHP 8.5，并将 `Ludo\Database\Builders\Builder` 重构为不可变查询构造器。请按本文顺序逐项检查后再升级。

- [环境要求](#环境要求)
- [第一部分：会报错的破坏性变更](#第一部分会报错的破坏性变更)
- [第二部分：不报错但结果会变的静默行为变化](#第二部分不报错但结果会变的静默行为变化)
- [排查命令](#排查命令)
- [新功能](#新功能)
- [Bug 修复](#bug-修复)
- [运行框架自身测试](#运行框架自身测试)

## 环境要求

| 项目 | 2.x | 3.0 |
|---|---|---|
| PHP | `>=8.0` | `>=8.5` |
| symfony/console | `^7.3` | `^8.2` |

依赖方将约束改为：

```json
"ludo/framework": "^3.0"
```

## 第一部分：会报错的破坏性变更

这类变更会抛 `TypeError` / `Error` / `ArgumentCountError` / `E_WARNING`，跑一遍测试即可发现。

### 1. Builder 不可变：链式方法返回副本

所有链式方法（`where`/`join`/`limit`/`field`/`setField`/`orderBy`/`groupBy`/`having`/`distinct`/`setTableAlias`/`sql` 等）不再修改当前对象，而是返回新实例。依赖"上一行设置、下一行生效"的写法会丢失条件：

```php
// 旧（不再生效）
$dao->tbl()->where('id > ?', [10]);
$rows = $dao->fetchAll();          // 新版：条件已丢失，返回全部记录

// 新
$rows = $dao->tbl()->where('id > ?', [10])->fetchAll();

// 需要复用时保存返回值
$query = $dao->tbl()->where('status = ?', [1])->limit(20, 40);
$list  = $query->fetchAll();
$total = $query->recordsCount();   // 自动忽略 limit/order，见第二部分
```

这些方法以及 `Dao::hasA()`、`Dao::tbl()` 都标注了 PHP 8.5 的 `#[\NoDiscard]`，丢弃返回值会触发**运行时 `E_WARNING`**：

```
The return value of method Ludo\Database\Builders\Builder::where() should either be used
or intentionally ignored by casting it as (void)
```

> ⚠️ 该警告会经过 `set_error_handler()`。如果你的项目把 warning 转为异常，旧写法升级后会**在线上直接抛出**。请先在测试环境开启 PHPUnit 的 `failOnWarning="true"`，把旧写法全部排查掉再上线。确需忽略返回值时用 `(void)$builder->where(...)`。

### 2. `Dao::hasA()` 返回带关联的 Dao 副本

原 Dao 不再被修改，必须链式使用返回值：

```php
// 旧
$dao->hasA('User u', 'u.name as authorName');
$row = $dao->fetch($id);

// 新
$row = $dao->hasA('User u', 'u.name as authorName')->fetch($id);
```

### 3. join 类型改为 `JoinType` enum

`Builder::LEFT_JOIN` / `INNER_JOIN` / `RIGHT_JOIN` 常量已移除，`Builder::join()` 的第 4 个参数只接受 `Ludo\Database\Builders\JoinType`：

```php
use Ludo\Database\Builders\JoinType;

// 旧
$builder->join('profile p', 'p.uid = user.id', 'p.name', Builder::LEFT_JOIN);

// 新
$builder->join('profile p', 'p.uid = user.id', 'p.name', JoinType::Left);
```

`Dao::hasA()` 仍兼容短名字符串 `'left'` / `'inner'` / `'right'`，非法值抛 `InvalidArgumentException`。

### 4. `Dao::count()` 第三个参数改为去重字段

```php
// 旧：bool $distinct（传 true 实际生成非法的 count(DISTINCT 1)）
$dao->count('status = ?', [1], true);

// 新：string $distinctFields
$dao->count('status = ?', [1], 'userId');   // count(DISTINCT userId)
```

传 `bool` 会抛 `TypeError`。

### 5. `array_first()` / `array_last()` 改用 PHP 8.5 原生函数

框架自定义的同名 helper 已删除。原生函数**只接收一个数组参数**，返回首/尾元素（空数组返回 `null`），旧的「callback + default」调用会抛 `ArgumentCountError`。需要按条件查找时改用 `array_find()`，**注意回调参数顺序相反**：

```php
// 旧：callback 参数是 ($key, $value)
$item = array_first($list, fn($k, $v) => $v['age'] > 18, $default);
$last = array_last($list, fn($k, $v) => $v['age'] > 18, $default);

// 新：array_find 回调参数是 ($value, $key)
$item = array_find($list, fn($v, $k) => $v['age'] > 18) ?? $default;
$last = array_find(array_reverse($list), fn($v, $k) => $v['age'] > 18) ?? $default;

// 不带条件时直接用原生
$first = array_first($list);
```

### 6. 属性改为 `readonly`

以下属性构造后不可再写，子类在构造函数之外赋值会抛 `Error`：

| 类 | readonly 属性 |
|---|---|
| `Database\Connection` | `tablePrefix`, `config`（`pdo`/`database` 因支持重连仍可写） |
| `Database\Dao` | `tblName`, `connection`, `builder` |
| `Database\Builders\Builder` | `db`, `tableName`, `tableAlias` |
| `Database\DatabaseManager` | `factory` |
| `Database\QueryException` | `sql`, `params` |
| `Redis\RedisManager` | `config` |
| `AsyncTask\Message` | `job` |
| `AsyncTask\MessageQueue\RedisMessageQueue` | `redis`, `timeout`, `retryDelaySeconds`, `handleTimeout`, `channel` |
| `Server\Server` | `processName` |
| `AsyncTask\MessageQueue\Channel` | **整个类改为 `readonly class`**，继承它的子类也必须声明为 `readonly class` |

### 7. 删除 `Builder::addJoinField()`

该 protected 方法会直接修改 `$this`，与不可变设计冲突，已删除。覆写或调用过它的子类请改为覆写 `join()`。

### 8. Builder 内部状态字段调整（仅影响继承 Builder 的子类）

| 旧字段 | 新字段 |
|---|---|
| `string $join` | `array $joins` |
| `string $where` | `array $where`（`['sql' => ..., 'params' => ...]`） |
| `string $having` | `array $havings` |
| `array $params` | 删除，参数随各子句保存，由 `bindings()` 汇总 |
| `string $sql` / `string $userSql` | 删除 `$sql`；`$userSql` 改为 `array` |
| `string $limit` | `?int $limitRows` + `int $limitOffset` |
| `constructSql()` / `reset()` | 删除，改用纯函数 `toSql()` |

### 9. `Connection::setFetchArgument()` 参数放宽为 `mixed`

签名由 `?int` 改为 `mixed`（以支持 `PDO::FETCH_CLASS` 传类名），`getFetchArgument()` 返回值同步改为 `mixed`。用窄类型覆写这两个方法的子类会在**类加载时 Fatal Error**，需同步修改签名。

`setFetchMode()` / `setFetchArgument()` 已标记 `@deprecated`，请改为按查询传参（见[新功能](#新功能)）。

### 10. Symfony Console 8：`Application::add()` 已移除

如果项目自己的命令行入口脚本（如 `bin/console`）用了 `$app->add($command)`，需要改为：

```php
$app->addCommand($command);
```

## 第二部分：不报错但结果会变的静默行为变化

> 这部分**最危险**：代码照常运行，但查询结果和以前不同。请重点检查统计、分页、报表相关代码。

| 场景 | 2.x 行为 | 3.0 行为 | 需要检查 |
|---|---|---|---|
| 没有 `groupBy()` 时使用 `having()` | HAVING 被丢弃（带参数时还会报 HY093） | HAVING 生效，作用于整个结果集 | 结果集可能**变少** |
| 有 `groupBy()` 时 `recordsCount()` / `Dao::count()` | 返回**第一组**的行数 | 返回**分组数**（`SELECT count(*) FROM (...) t`），此时 `$distinctFields` 被忽略 | 统计数字会变化 |
| 带 `limit()`/`orderBy()` 的 Builder 调 `recordsCount()` | 继承 LIMIT/OFFSET，翻页越界时返回 0 | 忽略 limit/order，返回总数 | 分页总数会变化 |
| 带 join 字段的 Builder 调 `recordsCount()` | `count(*)` 追加在 join 字段后，取首列拿到的是 join 字段值 | count 表达式替换所有已选字段 | — |
| `limit(1, 10)->fetch()` | 强制 `LIMIT 1 OFFSET 0`，取第 1 行 | 保留 offset，取第 11 行 | 依赖旧行为的代码 |
| `hasA()` 之后调 `exists()` / `fetchColumn()` / `findColumn()` / `maxId()` | 关联字段排在前面，取到关联表的值；`maxId()` 可能报 ambiguous column | 返回本表的列，`id` 已用主表名限定 | — |
| `where()` 多次调用 | 后一次覆盖前一次 | **语义不变**，仍然覆盖 | 组合条件请写在同一次调用：`where('a = ? AND b = ?', [1, 2])` |
| `having()` 多次调用 | 后一次覆盖 SQL，但参数累加 | 用 `AND` 追加，SQL 与参数一致 | — |
| `Dao::lastSql()` 不传参 | 基本总是返回 `''` | 返回连接上最后实际执行的 SQL | 日志/调试代码 |
| `Builder::sql()` 不传参 | 返回上次构造的 SQL（通常为空） | 返回当前状态的 SQL 预览 | — |
| `ServiceProvider::delDBHandler()` / `delRedisHandler()` | 把缓存项置为 `null`（无参时键为 `null`） | 先解析默认连接名，再 `unset` | — |
| `Builder::insert()` / `update()` 传空数组 | 返回 `false`（被转为 `0`） | 返回 `0` | — |

另外注意：同一条查询的 join / where / having **必须使用同一种占位符风格**（全部 `?` 或全部 `:name`）。参数按 join → where → having 的顺序拼接，混用会让 PDO 报错。

## 排查命令

在业务项目根目录执行（`app/` 换成你的源码目录），逐条处理命中结果：

```bash
# 第一部分：会报错的变更
grep -rnE "(LEFT|INNER|RIGHT)_JOIN" app/                       # → JoinType enum
grep -rnE "\barray_(first|last)\(" app/                         # → array_find / 原生函数
grep -rnE "addJoinField|constructSql|->reset\(\)" app/          # → Builder 子类
grep -rnE -e "->count\([^)]*,\s*(true|false)\s*\)" app/            # → count() 第三参
grep -rnE "setFetch(Mode|Argument)" app/                        # → 按查询传参
grep -rnE "extends\s+(Channel|Builder|Connection|Dao)\b" app/   # → readonly / 签名检查
grep -rnE "\\\$app->add\(|Application.*->add\(" app/ bin/        # → addCommand()

# 不可变：找出"调用后不接收返回值"的写法（最终以 failOnWarning 跑测试为准）
grep -rnE "^\s*\\\$[a-zA-Z_]+->(hasA|tbl\(\)->)" app/

# 第二部分：静默行为变化，逐个人工确认结果是否符合预期
grep -rnE -e "->having\(" app/
grep -rnE -e "->groupBy\(" app/
grep -rnE -e "->(recordsCount|count)\(" app/
grep -rnE -e "->limit\([^)]*,[^)]*\)->fetch\(" app/
```

## 新功能

- **`JoinType` enum**：`JoinType::Left` / `Inner` / `Right`。
- **join 参数绑定**：`join()` 新增末位参数 `array $params = []`，ON 条件里可以用占位符：

  ```php
  $dao->tbl()->join('profile p', 'p.uid = user.id AND p.type = ?', 'p.name', JoinType::Left, ['vip']);
  ```

- **`Builder::onlyField(string $field)`**：替换（而不是追加）已选字段，用于单列查询。`setField()` 仍是追加语义。
- **`Builder::toSql()`**：公开的纯函数，返回当前状态的 SQL，不产生副作用。
- **按查询传 fetch 选项**：`Connection::select()` / `selectOne()` 新增 `?int $fetchMode = null, mixed $fetchArgument = null`，只对本次查询生效，不再改写连接状态：

  ```php
  $connection->select($sql, $params, PDO::FETCH_CLASS, UserDto::class);
  ```

- **`Connection::getLastQuery()`**：返回最后执行的 SQL（不依赖 debug 模式）。Swoole 下每个协程有独立的 Connection，不会串协程；手工跨协程共享同一个 Connection 时不受此保护。
- **安全复用查询**：同一个 Builder 可以分叉、复用，执行查询不会修改它。

## Bug 修复

- 修复旧版 `reset()` 清理不完整导致绑定参数泄漏到下一次查询（HY093）。
- 修复 `fetchAllUnique()` 等方法把 `FETCH_COLUMN|FETCH_UNIQUE` 留在连接上，导致之后的 `select()` / `selectOne()` 返回结构异常。
- 修复 `hasA()` 后 `fetch($id, '*')` 生成非法 SQL `SELECT note,*`，裸 `*` 现在会自动变为 `{表别名}.*`。
- 修复 `hasA()` 的关联字段残留在原 Dao 上，导致后续查询取错列、`count()` 抛 `TypeError`、重复关联同一别名失败。
- 修复 `Dao::showCreate()` 返回类型声明为 `array` 但实际返回字符串导致的 `TypeError`。
- PHP 8.5 兼容：
  - `PDO::MYSQL_ATTR_INIT_COMMAND`（8.5 弃用）改为 `Pdo\Mysql::ATTR_INIT_COMMAND`。
  - `Connection::$fetchArgument` 默认值由 `0` 改为 `null`，避免 `fetchAll(PDO::FETCH_ASSOC, 0)` 抛 `ArgumentCountError`。
  - `delDBHandler()` / `delRedisHandler()` 不再把 `null` 用作数组键（8.5 弃用）。

## 运行框架自身测试

测试依赖两个被 git 忽略的本地配置文件，clone 后需要自行创建：

- `config.inc.php`：定义 `SITE_ROOT` 等常量（`tests/bootstrap.php` 会加载它）。
- `config/database.php`：数据库集成测试使用其中名为 `mysql2` 的连接，结构如下：

  ```php
  return [
      'default' => 'mysql',
      'connections' => [
          'mysql2' => [
              'driver'    => 'mysql',
              'host'      => '127.0.0.1',
              'database'  => 'test',
              'username'  => 'root',
              'password'  => '',
              'charset'   => 'utf8mb4',
              'collation' => null,
              'prefix'    => '',
          ],
      ],
  ];
  ```

```bash
composer install
vendor/bin/phpunit                         # 全部套件
vendor/bin/phpunit --testsuite database    # 仅数据库（单元 + MySQL 集成，使用临时表，无副作用）
```

MySQL 不可达时集成测试自动跳过；未安装 ext-redis 时异步队列测试自动跳过。测试中任何 deprecation 都会直接导致失败。
