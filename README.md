# ludo-framework

基于 Swoole 的 PHP 框架，提供数据库 Dao / 查询构造器、Redis、异步任务队列、上下文、命令行等组件。

## 环境要求

- PHP >= 8.5
- 扩展：pdo、redis、openssl、json、mbstring（运行服务需要 swoole）

## 安装

```bash
composer require ludo/framework:^3.0
```

## 从 2.x 升级

3.0 是不向下兼容的版本（PHP 8.5、不可变查询构造器等），升级前请阅读 **[UPGRADE-3.0.md](UPGRADE-3.0.md)**，其中包含破坏性变更清单、静默行为变化表和排查命令。

## 测试

见 [UPGRADE-3.0.md › 运行框架自身测试](UPGRADE-3.0.md#运行框架自身测试)。
