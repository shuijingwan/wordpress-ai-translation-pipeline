# P6 共享基础设施工程记录

> 历史记录。下文 CDN 自动清理和补写缓存回执的步骤已经退役。当前操作以[翻译发布与 CDN 自然过期](cdn-cache-policy.md)为准，禁止恢复旧队列。

P6-A 正式退役标签专用 URL 跳转。共享合并计划保留 `cache_urls` 作为删除前精确缓存键，继续持久化 `swq_ml_tag_aliases`、合并计划和阶段，不依赖跳转记录完成删除和恢复。既有完成日志的 `redirects` 字段原样保留；缓存仓库只在恢复旧计划时读取其中的旧地址用于失效。tag-merge 移除 Nginx 导出器，历史标签合并继续由唯一主仓库维护。生产发现 P0 前的 Nginx 专用标签 map 另含两条系列保护规则和原有 `/en/` 域迁移，实际逐行精准退役标签规则，保留其余保护及常规路由；生产配置、完整备份和证据详见私有交付报告。

P6-B 复用 P5 的日期/ID 顺序预览与正式 SlyTranslate 队列。`history --target=ja --limit=0` 只读生成完整本轮固定范围；`history-run start --target=ja --plan=<实际完整预览SHA>` 建立持久化范围并单篇入原生队列。原有外部 CLI Cron 执行 WordPress 原生 worker 和五分钟原生协调事件；每个已验证成功的原生 job 通过现有 native draft 流程及媒体处理后，由正式 WordPress 发布，验证日期、正文/标题/摘要 SHA、术语、主分类、媒体、全语言关联、源系列相对顺序、真实公开 HTTP 和 canonical 再继续下一篇。只读 `history-run status` 查看状态，`history-run pause` 在边界暂停，`history-run resume` 继续现有任务和已保存草稿。未知或状态不明的 API 请求保留发送回执，不自动重发；按完整实际请求身份保存返回响应，用于同一历史源的安全重试，不重复计费。已确认 429 且无用量/完成内容的回执仅在明确恢复操作时允许一次有界重试，原回执保留。产品常规翻译路径仍保持新译文草稿行为，自动发布开关不启用。旧直接数据库正文回写 fallback 已通过正式 WordPress 保存接口及精确内容过滤替代。

隔离真实 WordPress 验证命令（从主仓库执行）

- `tmp/p0-php tests/multilingual-integration.php tmp/p3-closeout-p0`：113 项，通过四语言合并、精确名称、文章关系、删除后旧 ID、恢复和重复执行，新计划无跳转义务。
- `tmp/p0-php tests/p6-history-publication-integration.php tmp/p3-closeout-p0`：包含 P1 142 项、187 次模拟请求（177 次 Sol）及 P6 真实 WP-Cron 严格顺序、草稿发布、日期、系列、暂停、恢复、429 有界恢复和未知请求禁止重发。隔离所有真实外部 API。
- `php /home/wangqiang/code/wordpress-polylang-w3tc-cache-compat/tests/multilingual-invalidation-test.php`：精确 URL、真实关系缓存组回调及多语言公开状态回归。

生产实例、具体任务与受控恢复点，以及实际费用和剩余范围，仅记录于忽略的私有 `tmp/p6-audit/` 报告。未推送远程仓库。

## P6 生产原生 Cron 调度的定向根因修复

首次完整范围和单篇原生 job 持久化成功，但启动 CLI Cron 后，权威数据库中的协调事件和 worker 事件均丢失，且尚无任何真实 API 请求回执。先安全暂停当前 job，未取消或创建重复 job。真实 WordPress 集成复现 Host 局部陈旧 `alloptions` 缓存导致另一个 Host 已持久化的 `cron` 事件不可见，并被后续原生调度更新覆盖。缓存兼容仓库通过正式 `pre_option_cron` 扩展仅在外部 Cron 或持久对象缓存环境读取权威 WordPress 原生 cron 选项，全部写入仍走原生 WP-Cron API。避免为了每个调度事件全量清理选项缓存。隔离实际 `wp_schedule_single_event` / `wp_unschedule_event` 验证陈旧缓存、真实数据库事件、同站其他事件保留，测试 `tmp/p0-php tests/p6-cron-cache-integration.php tmp/p3-closeout-p0` 通过。

恢复前生产实际 38 项无生成请求运行验收通过。历史协调器直接从原已冻结范围取下一篇，核验当前源文章、目标关系和任务指针，再复用原生入队机制，消除逐篇两次重复全站预览。完整 P1/P6 真实 WordPress 隔离回归再次通过。原生恢复后权威 Cron 数据恰好一个协调事件、一个原 worker、原有 25 个其他事件。完整生产状态留在私有交付报告。

## P6 首批实测外部缓存收敛

首篇真实生产发布后 Origin 三语 hreflang 完整，实际现有中英文 CDN 缓存仍输出发布前双语关系。现有 W3TC 正常按正式接口完成源站精准失效；外部缓存通过既有已授权 EdgeOne/Cloudflare 正式精确 URL 客户端完成。生产直连 Cloudflare 区域身份与权限验证通过。`tools/history-cdn-manifest.php` 仅从当前正式历史发布日志投影实际仍为公开的完整语言组 URL；`tools/history-cdn-purge.py` 复用已验证的既有 provider client 模块、具体 URL、有限批次和持久化回执，不保存认证头或输出认证信息。具体 CDN 维护使用当前生产已确认的域名/provider 归属。`tools/history-cron-wrapper.sh` 在原有五分钟 flock CLI Cron 中顺序执行原生 WordPress Cron 与本轮待清理公开文章 URL，不另建服务或定时任务；完整发布与缓存记录成功后写入完成标识。实际前两篇 6 个具体 URL 取得两家 provider 正式清理成功，Origin/CDN 三语言合计 12/12 实际 HTTP200、canonical 和 hreflang 全部正常。上述脚本生产身份、原 crontab 备份和运行记录位于服务器私有 P6 目录。

## P6/P7 共享 HTTPS 源站发布验收（2026-12-22）

中文 ID 628 的日语译文 ID 28667 已正式发布，原生任务成功，源文及目标正文、标题、摘要身份均与原回执一致。阿里云访问 Cloudflare 路径发生 HTTPS 连接超时，保持正式域名及 TLS 校验直接连接本机源站可以取得 HTTP 200 和正确 Canonical。共享 `history_publish()` 同时服务 P6 历史任务和 P7 自动发布。

正式 `verify_published_url()` 核对 Polylang 当前已注册语言的正式 origin（scheme、host、port），对自有 HTTPS 发布验收调用 WordPress HTTP API，并通过请求实例专属的 `http_api_curl` 和 `CURLOPT_RESOLVE` 连接 `127.0.0.1`。继续使用正式 URL、Host、TLS SNI、有效证书校验、零重定向、20 秒超时、262144 字节响应上限及 HTTP 200 / Canonical 精确校验。每次请求结束后及时移除临时 hook。普通 HTTP 开发 fixture 延续原请求方式。源站成功后原共享发布流程继续持久化结果及处理精确 CDN 失效，外部可达性属于独立的 CDN 运行验收。源站连接、TLS、非 200 或 Canonical 不一致仍进入现有阻断及恢复处理，继续使用原错误代码与 P9 通知。

真实本地 TLS 回环服务器和 WordPress 隔离测试：`python3 tests/p6-public-origin-integration.py <PHP命令完整路径> <隔离WordPress路径>`。专项覆盖四语言正式域名、Host/SNI、TLS、响应异常、临时请求 hook 清理及嵌套普通请求隔离。`tests/p6-history-publication-integration.php` 与 `tests/p7-automation-integration.php` 验证已经发布的成功译文遇到访问验收失败后，正式恢复复用同一文章及原生回执。生产 P6 的已发布译文可在身份与源站验收通过后通过原 `history-run resume --target=ja` 恢复。本次生产交付前后的实际状态及请求证据保存于 `tmp/p6-origin-public-verification/`。
