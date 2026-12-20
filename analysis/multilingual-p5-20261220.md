# P5 工程记录

基线 `7e21d91b36614e6b9c7003573afcd0092715db2e`。新增有持久化请求回执、独立字段身份校验、合并预览日志及最终覆盖复核的全量术语 CLI。复用 P0 分类父节点递归、精确目标语言名称查询、整组标签合并及缓存通知，复用 P1 正式 Connector 与 Sol xhigh 请求及用量记录。

首次公开历史文章译文继承实际源日期与 GMT 日期，目标文章实际修改时间由 WordPress 生成。覆盖已有译文保留原日期及公开 slug。仅在受控流水线保存和生成目标译文的 Polylang 同步回调中暂时抑制日期同步。

新建翻译系列沿用中文源系列的实际 PublishPress Part 次序。原生 Part 元数据变化、发布状态变化触发请求结束后的现有 P2 顺序校验与执行。已有未纳入管理的英文系列不会因此改变。历史翻译预览按照公开中文原创文章日期和 ID 升序，已有有效译文直接排除，执行通过正式队列且需要精确计划确认。P5 不执行历史队列。

隔离验证：`tmp/p0-php tests/p1-pipeline-integration.php tmp/p3-closeout-p0` 141 项通过，176 个模拟 Sol 请求符合正式参数。`tmp/p0-php tests/p5-series-integration.php tmp/p3-closeout-p0` 5 项通过。受控 WP-CLI `eval-file tools/multilingual-term-build.php` 执行 4 源对象两批应用、精确同名合并、重复运行和最终验证，标签 2 个初始 IDs 覆盖至 1 个正式目标，2 级分类完整，0 个付费请求、0 个异常。

操作入口：`wp --user=<operator> eval-file tools/multilingual-term-build.php <private-mode-0700-dir> plan <target> [reviewed-seed.json]`，先生成持久计划，再按需 `generate <target> <batch-count>`，`apply <target> <term-count>`，`verify <target>`。每个请求写入发送/返回/失败回执，已核实译文不会重复付费；未知发送状态或失败需按回执确认。不启动其他历史翻译。完整生产执行材料保存在忽略目录 `tmp/p5-audit/`，实际生产状态以独立交付记录为准。

## P5 生产实测补充根因

生产域名配置数据库实际记录三门语言，但日语 Host 在普通前台 PHP 请求的 init 阶段从 W3TC Redis 命中旧两语言 `polylang` option 及旧语言 transient。既有 `w3tc-polylang-domain-fix.php` 已动态读取 Polylang domain 配置，不需要新增固定日语分支。缓存仓库独立 checkpoint `890e3c4273c3d72229f58da068f0a38ee36a912a` 将 Polylang 域名/语言配置及 WPCode 编译片段更新所需的特定缓存组跨 Host 失效纳入正式共享机制；实际 W3TC 2.11.1 Redis 四 Host 共十组验证通过。

术语任务增设显式 `repair`（仅已正常返回但字段校验失败的译文进行一次定向修复，未知或传输失败不自动重放）、`recover`（仅已记录的应用失败进行无模型的重新验证和应用），最终 `verify` 还检查实际正式译名、系列分组及当前源对象覆盖，而非单纯初始计数。受控实际 Connector 验证仅一个已返回错误字段产生一次模拟请求，未知结果不重放。历史任务仅公开中文原创且未生成的文章，区分既有公开译文、已有未发布有效译文、异常及失败。按实际日期、ID 入原生 WP-Cron 串行队列，保存既有原生队列 job ID，拒绝重复活跃任务，已失败或取消需明确恢复操作。`tests/p5-history-integration.php` 已通过真实 WP-Cron 顺序、重复、失败和恢复验证，全部 HTTP 拦截。本轮不会执行历史翻译入口。

术语真实生成期间实证 SlyTranslate 原生低信息检测把无空格文字的连续 Unicode 字母误视为单个词。生产已有 ICU，P5 仅在原生 `invalid_translation_low_information` 且输出为无空格自然文字时，使用目标语言 ICU 的真实词边界制作校验副本，重新执行原生全部规则，实际译文不插任何空格。`tests/p5-field-segmentation-integration.php` 在启用本地同类 PHP intl 的真实 WordPress/SlyTranslate 环境中验证中日两种书写系统，真实低信息及 URL 漂移仍拒绝。P1 最终 142 项集成检查、177 个模拟 Sol 请求通过。P5 原生 WP-Cron 历史队列、系列、术语恢复和缓存回归另有独立证据。

独立恢复 P3 审核备份的新本地库验证三篇正式原始 Gutenberg 使用 `prepare_client_translation` / `apply_client_translation` 保存流程、原生媒体附件创建和全部批准媒体文本、先草稿后公开、实际中文日期继承及源系列相对顺序。9448、13834、16915 实际公开正文 SHA-256 分别为 `a1ee2933c4f7502177672f6a3e4e65c992313ffe22f03ed773c809e3704ea2b1`、`ba487c4f2cd2ba4b70bea981de08ab73cf6be7376439d6665c5cefb363a4bc27`、`6143ff02a6738a7551dee9ddc640e5d30e362201f9d60669d34d06aff9006731`。全部零模型请求。P5 亦对正式 WPCode 保存接口、条件状态和原生 Polylang 公共模板标记进行隔离验证；实际生产公开 FSE 源内容经真实 WordPress 解析/序列化检验全部 12 类文本标记均存在。术语已生成译名的应用阶段显式禁止外部 HTTP，避免任何不可预期的额外付费或网络操作。

P5 实际自定义代码审计还确认站点原有 `swq_blocked_posts_404_is_blocked()` 公开访问策略（文章仍为 publish 但返回真实 HTTP 404）。历史顺序预览现复用该已有策略，并排除密码保护文章。真实 WP-Cron 回归再次验证先后顺序、明确公开范围、失败及恢复规则。该维护入口不启动 P5 历史翻译。

实际生产 PublishPress 公共选项及选用的三个视觉布局包含独立的中文公共文本（系列部分、导航按钮、系列列表），文章浏览量选项包含 `Views:`。新增标准 `site-languages/wpml-config.xml` 声明原生 Polylang 可翻译的系列模板及浏览量标签选项；实际视觉布局仅使用现有 PublishPress 公开字段过滤器与 Polylang 字符串目录，继续保留 WPCode 当前公共界面维护入口。真实本地 WordPress/Polylang 原生 XML 选项测试、三种实际 PublishPress 设置过滤器、原有中文内容及布局样式保持均通过。以后新增语言可在同一正式原生字符串目录维护。
