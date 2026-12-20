# P5 工程记录

基线 `7e21d91b36614e6b9c7003573afcd0092715db2e`。新增有持久化请求回执、独立字段身份校验、合并预览日志及最终覆盖复核的全量术语 CLI。复用 P0 分类父节点递归、精确目标语言名称查询、整组标签合并及缓存通知，复用 P1 正式 Connector 与 Sol xhigh 请求及用量记录。

首次公开历史文章译文继承实际源日期与 GMT 日期，目标文章实际修改时间由 WordPress 生成。覆盖已有译文保留原日期及公开 slug。仅在受控流水线保存和生成目标译文的 Polylang 同步回调中暂时抑制日期同步。

新建翻译系列沿用中文源系列的实际 PublishPress Part 次序。原生 Part 元数据变化、发布状态变化触发请求结束后的现有 P2 顺序校验与执行。已有未纳入管理的英文系列不会因此改变。历史翻译预览按照公开中文原创文章日期和 ID 升序，已有有效译文直接排除，执行通过正式队列且需要精确计划确认。P5 不执行历史队列。

隔离验证：`tmp/p0-php tests/p1-pipeline-integration.php tmp/p3-closeout-p0` 141 项通过，176 个模拟 Sol 请求符合正式参数。`tmp/p0-php tests/p5-series-integration.php tmp/p3-closeout-p0` 5 项通过。受控 WP-CLI `eval-file tools/multilingual-term-build.php` 执行 4 源对象两批应用、精确同名合并、重复运行和最终验证，标签 2 个初始 IDs 覆盖至 1 个正式目标，2 级分类完整，0 个付费请求、0 个异常。

操作入口：`wp --user=<operator> eval-file tools/multilingual-term-build.php <private-mode-0700-dir> plan <target> [reviewed-seed.json]`，先生成持久计划，再按需 `generate <target> <batch-count>`，`apply <target> <term-count>`，`verify <target>`。每个请求写入发送/返回/失败回执，已核实译文不会重复付费；未知发送状态或失败需按回执确认。不启动其他历史翻译。完整生产执行材料保存在忽略目录 `tmp/p5-audit/`，实际生产状态以独立交付记录为准。
