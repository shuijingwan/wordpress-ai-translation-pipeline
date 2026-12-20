# P6 共享基础设施工程记录

P6-A 正式退役标签专用 URL 跳转。共享合并计划保留 `cache_urls` 作为删除前精确缓存键，继续持久化 `swq_ml_tag_aliases`、合并计划和阶段，不依赖跳转记录完成删除和恢复。既有完成日志的 `redirects` 字段原样保留；缓存仓库只在恢复旧计划时读取其中的旧地址用于失效。tag-merge 移除 Nginx 导出器，历史标签合并继续由唯一主仓库维护。生产发现 P0 前的 Nginx 专用标签 map 另含两条系列保护规则和原有 `/en/` 域迁移，实际逐行精准退役标签规则，保留其余保护及常规路由；生产配置、完整备份和证据详见私有交付报告。

P6-B 复用 P5 的日期/ID 顺序预览与正式 SlyTranslate 队列。`history --target=ja --limit=0` 只读生成完整本轮固定范围；`history-run start --target=ja --plan=<实际完整预览SHA>` 建立持久化范围并单篇入原生队列。原有外部 CLI Cron 执行 WordPress 原生 worker 和五分钟原生协调事件；每个已验证成功的原生 job 通过现有 native draft 流程及媒体处理后，由正式 WordPress 发布，验证日期、正文/标题/摘要 SHA、术语、主分类、媒体、全语言关联、源系列相对顺序、真实公开 HTTP 和 canonical 再继续下一篇。只读 `history-run status` 查看状态，`history-run pause` 在边界暂停，`history-run resume` 继续现有任务和已保存草稿。未知或状态不明的 API 请求保留发送回执，不自动重发；按完整实际请求身份保存返回响应，用于同一历史源的安全重试，不重复计费。已确认 429 且无用量/完成内容的回执仅在明确恢复操作时允许一次有界重试，原回执保留。产品常规翻译路径仍保持新译文草稿行为，自动发布开关不启用。旧直接数据库正文回写 fallback 已通过正式 WordPress 保存接口及精确内容过滤替代。

隔离真实 WordPress 验证命令（从主仓库执行）

- `tmp/p0-php tests/multilingual-integration.php tmp/p3-closeout-p0`：113 项，通过四语言合并、精确名称、文章关系、删除后旧 ID、恢复和重复执行，新计划无跳转义务。
- `tmp/p0-php tests/p6-history-publication-integration.php tmp/p3-closeout-p0`：包含 P1 142 项、187 次模拟请求（177 次 Sol）及 P6 真实 WP-Cron 严格顺序、草稿发布、日期、系列、暂停、恢复、429 有界恢复和未知请求禁止重发。隔离所有真实外部 API。
- `php /home/wangqiang/code/wordpress-polylang-w3tc-cache-compat/tests/multilingual-invalidation-test.php`：精确 URL、真实关系缓存组回调及多语言公开状态回归。

生产实例、具体任务与受控恢复点，以及实际费用和剩余范围，仅记录于忽略的私有 `tmp/p6-audit/` 报告。未推送远程仓库。
