# ludo-framework

## 升级说明：Builder 不可变重构

自本版本起，`Ludo\Database\Builders\Builder` 重构为**不可变查询构造器**：所有链式方法（`where`/`join`/`limit`/`field` 等）返回克隆实例，子句与其绑定参数同存，SQL 构造（`toSql()`）为纯函数，查询执行不再修改构造器状态。由此彻底消除了旧版 `reset()` 手工清理导致的绑定参数跨查询泄漏（HY093）问题。

### 破坏性变更清单（升级前逐项检查）

1. **跨调用状态累积不再生效**：链式方法返回副本，旧写法 `$dao->tbl()->where(...); $dao->fetchAll()` 会丢失条件，请改为单链 `$dao->tbl()->where(...)->fetchAll()`。`Dao::hasA()` 同样返回副本，`$dao->hasA(...); $dao->fetch(...)` 必须改为链式。
2. **`Builder::join()` 类型参数收紧为 `JoinType` enum**：旧常量 `LEFT_JOIN`/`INNER_JOIN`/`RIGHT_JOIN` 已移除，传字符串抛 `TypeError`，请迁移到 `JoinType::Left` 等。`Dao::hasA()` 仍接受短名字符串。
3. **`Dao::count()` 第三参 `bool $distinct` → `string $distinctFields = ''`**：传 `true` 抛 `TypeError`，请改传去重字段（如 `'val'`）。
4. **`array_first()`/`array_last()` 签名变化**：自定义 polyfill 已删除，改用 PHP 8.5 原生函数，旧版「callback 过滤 + default」参数不再可用。
5. **`readonly` 属性**：Connection 的 tablePrefix/config、Dao 的 tblName/connection/builder、Builder 的 db/tableName/tableAlias 等，构造后写入抛 `Error`。
6. **删除 protected 钩子 `Builder::addJoinField()`**：覆写或调用过它的子类需迁移到覆写 `join()`。
7. **`Connection::setFetchArgument()` 参数 `?int` → `mixed`**：以窄类型 `?int` 覆写该方法的子类会因 PHP 参数逆变规则在加载时 Fatal Error，需同步放宽覆写签名。
8. **Builder 内部状态字段调整**：`$limit` 字符串拆为 `?int $limitRows` + `int $limitOffset`，直接读写过 `$this->limit` 的子类需适配。
9. **`#[\NoDiscard]` 警告**：丢弃链式方法（含 `sql()`）及 `Dao::hasA()`/`tbl()` 的返回值会触发 `E_WARNING`，确需忽略用 `(void)` 强转；建议开启 `failOnWarning` 让旧写法在测试中暴露。
10. **PHP >= 8.5**：composer 约束已提升，旧运行时无法安装。

兼容面：所有单链用法（如 `$dao->tbl()->where(...)->fetchAll()`）、全部 Dao 查询方法、Builder 空壳子类与 BuilderFactory 不受影响。`where()` 覆盖、`having()` 追加的既有语义刻意保留（已在两者 docblock 中明确）：`where('a=?')->where('b=?')` 会**丢弃前一个条件及其参数**，组合条件请写在同一次调用里：`where('a = ? AND b = ?', [1, 2])`。

### 新增与修复

- `join()` 末位新增可选参数 `array $params = []`，ON 条件中的占位符现在可以绑定参数：

  ```php
  $dao->tbl()->join('profile p', 'p.uid = user.id AND p.type = ?', 'p.name', JoinType::Left, ['vip']);
  ```

- `Dao::lastSql()` 修复：旧版恒返回空串。现在不传参时返回连接上最后真实执行的 SQL（`Connection::getLastQuery()`）；传入 Builder 时返回其 SQL 预览。`Builder::sql()` 无参调用同样返回当前状态的 SQL 预览。
- `hasA()` 关联后 `fetch('*')` 不再生成非法 SQL（旧版 `SELECT note,*`），裸 `*` 自动规范化为 `{表别名}.*`。
- PHP 8.5 兼容：`Pdo\Mysql::ATTR_INIT_COMMAND` 替代已弃用的 `PDO::MYSQL_ATTR_INIT_COMMAND`；`Connection::$fetchArgument` 默认改为 `null`（8.5 起 `fetchAll()` 严格按 fetch mode 校验参数个数）。
- 移除 helpers.php 中 `array_first()`/`array_last()` 的自定义 polyfill，改用 PHP 8.5 原生函数。**注意语义变化**：原生版只接收数组一个参数、返回首/尾元素值（空数组返回 `null`）；旧自定义版的「带 callback 过滤 + default」签名不再可用。
- 现代化：纯赋值构造器改为构造器属性提升，初始化后不再变化的属性加 `readonly`（Connection 的 tablePrefix/config、Dao 的 tblName/connection、Builder 的 db/tableName/tableAlias、Message 的 job、QueryException 的 sql/params 等）。**注意**：用户子类若曾在构造后修改这些属性，现在会抛 `Error`；Connection 的 pdo/database 因支持重连/切换仍可写。
- 新增 `Ludo\Database\Builders\JoinType` enum（`Left`/`Inner`/`Right`）。**`Builder::join()` 的 join 类型参数收紧为 `JoinType`**，旧字符串常量 `LEFT_JOIN`/`INNER_JOIN`/`RIGHT_JOIN` 已移除，传字符串会抛 `TypeError`，请迁移到 `JoinType::Left` 等。`Dao::hasA()` 仍接受 `JoinType|string`（短名 `'left'`/`'inner'`/`'right'` 自动规范化，非法值抛 `InvalidArgumentException`）。
- **fetch 选项参数化**：`Connection::select()`/`selectOne()` 新增可选参数 `?int $fetchMode = null, mixed $fetchArgument = null`，按查询传入、不再写入连接状态。修复了旧版 `fetchAllUnique()` 等查询把 `FETCH_COLUMN|FETCH_UNIQUE` 残留在连接上、静默改变后续 `select()`/`selectOne()` 结果形状的问题。`$fetchArgument` 放宽为 `mixed`，支持 `PDO::FETCH_CLASS` 传类名。`setFetchMode()`/`setFetchArgument()` 标记 `@deprecated`，仅作为未显式传参时的默认值回落；显式传参优先且不覆盖该默认值。Builder 内部已全部改为直接传参，不再调用 setter。
- **`hasA()` 改为返回带关联的 Dao 副本**，原 Dao 不再被修改。修复了旧版 JOIN/关联字段残留在同一 Dao 上导致后续 `fetchColumn()` 返回关联表值、`count()` 抛 TypeError、重复关联同一别名失败的问题。**破坏点**：依赖累积的旧写法 `$dao->hasA(...); $dao->fetch(...)` 不再生效，请改为链式 `$dao->hasA(...)->fetch(...)`。`Dao::$builder` 随之改为 `readonly`，子类若曾在构造后给它赋值会抛 `Error`。
- **新增 `Builder::onlyField()`，单列查询改为替换字段语义**：`setField()` 是追加（关联字段排在前面），在 `hasA()` 副本上用它会生成 `SELECT u.name,title` 这类 SQL，`fetchColumn()` 只取首列于是拿到关联表的值。`onlyField(string $f)` 用 `clone($this, ['fields' => [$f]])` 完全替换字段；`Dao::findColumn()`/`fetchColumn()`/`maxId()` 已改用该方法，`Dao::exists()` 改走 `recordsCount() > 0`。`maxId()` 同时把 `id`/`ORDER BY id` 限定为 `{主表}.id`，消除 join 后的 ambiguous column 错误。
- `recordsCount()`/`Dao::count()` 修复：count 表达式现在**替换**已选字段/关联字段（旧版追加在其后，`fetchColumn()` 取回首列导致带字段查询 count 抛 TypeError）；同时**清除 limit/order**——分页子句属于列表查询，旧版 count 继承 OFFSET 越界时返回 0。现在可安全复用同一 Builder 先取分页列表再取总数。**有 `groupBy()` 时改为包子查询统计分组数**（`SELECT count(*) FROM (...) t`，having 仍参与过滤），旧版只返回第一组的计数；此时 `$distinctFields` 被忽略。
- **`Dao::count()` 第三参从 `bool $distinct` 改为 `string $distinctFields = ''`**：旧版把 `true` 传给 `recordsCount(string)` 会生成非法的 `count(DISTINCT 1)`。现在直接传去重字段，如 `$dao->count('', [], 'val')` 生成 `count(DISTINCT val)`；传 `true` 的旧调用会抛 `TypeError`，请迁移。
- `Builder::fetch()` 保留调用方的 OFFSET：`$b->limit(1, 10)->fetch()` 现在执行 `LIMIT 1 OFFSET 10`（旧版强制重置为 OFFSET 0），只强制行数为 1。
- **删除 protected 钩子 `Builder::addJoinField()`**（全库无覆写无外部引用）：它直接修改 `$this`，子类若调用会破坏不可变性；关联字段现在直接合并进 `join()` 的那次 clone。覆写过该方法的子类需迁移到覆写 `join()`。
- `join()` docblock 明确：**同一条查询的所有子句（join/where/having）必须使用同一种占位符风格**。`bindings()` 按 join → where → having 顺序位置拼接参数，混用 `?` 与 `:name` 会让 PDO 直接报错。
- `Connection::$lastQuery` 协程安全性说明（docblock）：Swoole 下 `ServiceProvider` 按 `Coroutine::getCid()` 隔离，每协程独享 DatabaseManager/Connection，框架路径下 `getLastQuery()` 不会串协程；**手工跨协程共享同一 Connection 不受此保护**。
- CLI：`symfony/console` 约束明确为 `^8.2`（Symfony 8 移除了 `Application::add()`），`bin/ludo` 入口已迁移到 `addCommand()`。注意 `bin/ludo` 目前被 .gitignore 忽略，不随仓库分发。开发依赖锁定主版本：`phpstan/phpstan: ^2.1`、`phpunit/phpunit: ^13.0`。
- 修复无 `GROUP BY` 时 `having()` 的 SQL/绑定不一致：旧版 `toSql()` 丢弃 HAVING 子句但 `bindings()` 仍收集其参数，导致 HY093。现在 HAVING 独立于 GROUP BY 输出（无 GROUP BY 时对全结果集过滤，MySQL/PgSQL 均合法）。
- PHP 8.5 弃用修复：`ServiceProvider::delDBHandler()`/`delRedisHandler()` 无参调用时先解析默认连接名再操作缓存数组，不再把 `null` 用作数组键（8.5 起 E_DEPRECATED）；清理方式从置 null 改为 `unset`。
- **链式方法加 `#[\NoDiscard]`**（Builder 全部返回 `static` 的链式方法、`sql()` 及 `Dao::hasA()`/`Dao::tbl()`）：不可变改造后丢弃返回值意味着条件/join 静默丢失，现在会触发 E_WARNING（如 `The return value of method ... should either be used or intentionally ignored by casting it as (void)`）。确需忽略时用 `(void)` 强转豁免；建议项目开启 `failOnWarning` 让旧写法在测试中直接暴露。注意该警告在编译期发出，不走 `set_error_handler()`。

### 测试

```bash
composer install
vendor/bin/phpunit                    # 全部套件
vendor/bin/phpunit --testsuite database  # 仅数据库（单元 + 真实 MySQL 集成，临时表无副作用）
```

集成测试使用 `config/database.php` 的 `mysql2` 连接，数据库不可达时自动跳过；未安装 ext-redis 时异步队列测试自动跳过。
