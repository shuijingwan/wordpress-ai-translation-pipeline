# P2 日语公共能力及上线准备工程记录

2026-12-20。本地副本修改完成。生产保持只读，实际付费翻译调用为零。所有生产原始审计数据、公开标签关系快照、HTML 和原生合并预览保存在 Git 忽略的 `tmp/p2-audit/` 中。仓库只提交工程源码、测试及脱敏汇总。

## 1. 正式基线与仓库职责

| 仓库 | 已核验的进入 P2 的 HEAD | 职责 |
|---|---|---|
| wordpress-ai-translation-pipeline | `caf93160198f859ac83c1e5e7469e5bf1b8548b8`（P0 父提交 `b6eeaf5d189d21174bc6f95449dd89ac1265a1d5`） | P0 共享关系与标签规则，P1 正式翻译和媒体，P2 审计工具、历史系列顺序及外部 Cron 兼容 |
| tag-merge | `f02ae809a67fbefeb74d348180afb28333f0e3af` | 历史标签维护入口，继续委托 P0 唯一合并规则 |
| wordpress-polylang-w3tc-cache-compat | `713ce121400eed881e604833265041056e84d2dc` | 缓存兼容，P2 实际修复 checkpoint `4864c27126db029182c2be740c301954f9231960` |
| wordpress-blog-link-sanitizer | `560ae59d4467ffc751d5ac9354cf11977b5a760b` | 链接清理及已验证译文保护契约 |
| wordpress-ai-excerpt-backfill | `e2fd42f3c090aafd7adf24d564b924328a39ff0f` | 历史摘要独立补齐 |

已阅读 [P0 正式报告](multilingual-p0-20261220.md) 与 [P1 正式报告](multilingual-p1-20261220.md)。沿用实际生产 WordPress 7.2、Polylang 3.9.3、SlyTranslate 1.11.4、Connector 2.2.1、PublishPress Series 3.2.1、W3TC 2.11.1 的本地副本。本轮只读补取 TMS Extensions for Polylang 1.1.0、Yoast SEO 29.1、Twenty Twenty-Five 1.5、WPCode 2.4.3 及有关 MU Plugin。没有重新实现 P0/P1，没有新增仓库。主仓库进入 P2 时已有 tag-omission-20261020 未跟踪的历史调查文件，缓存仓库已有未跟踪调查文档，均保留并排除于提交。

## 2. 生产配置只读事实

2026-12-20 15:58:56（北京时间）取得实际生产数据库一致性只读快照。使用 `tools/p2-readonly-inventory.php` 在生产主机 PHP CLI 内复用既有数据库连接方式，连接信息仅在客户端内存中使用。启动只读事务后只执行带查询时限的 SELECT，完成后 rollback；未 bootstrap WordPress、调用缓存 API、执行 Cron 或 HTTP 翻译请求。输出仅包括允许的选项摘要、公开标签和文章元数据及公共模板结构，任意提示词文本、认证字段及 WPCode 原始代码均不输出。原始快照只放在本地忽略目录。

| 项目 | 实际数据库/源码 |
|---|---|
| `slytranslate_prompt` / `slytranslate_prompt_addon` | 均不存在。原生默认翻译指令使用来源和目标语言占位符，addon 为空；未发现保存的英语专项 prompt 或 addon。 |
| `slytranslate_model_slug` / 旧 `ai_translate_*` | 模型选项不存在，也未发现旧前缀的有效模型覆盖项。原生空值选择 AI Client 注册表首个满足生成条件的模型。 |
| 自动术语、自动发布、slug | `slytranslate_translate_terms`、`slytranslate_new_post`、`slytranslate_translate_slugs` 均不存在，源码默认值均为 0。术语 glossary 0 条。当前无已保存的 SlyTranslate 队列 job。 |
| Connector provider 顺序 | Zhipu 360 秒、DeepSeek 360 秒、Sol 代理 600 秒，均启用。Sol provider 显式默认 `gpt-6.2-sol`，已保存的模型发现缓存包含该模型（94 个模型标识）。官方 OpenAI provider 插件启用，未见数据库凭据配置；运行时环境凭据和网关权限未确认，未读取其值。 |
| 其他覆盖 | 未发现显式 direct API 或强制直连配置、独立推理级别选项；WPCode 启用代码指纹未发现模型或提示词覆盖。 |
| Polylang | force_lang=3（每语言域名），zh 默认，zh/en 域均明确，浏览器重定向关闭，rewrite 开启，媒体开启。同步仅 post_date、post_format；额外翻译 taxonomy 为 series 和 series_group。 |

**实际优先级。** SlyTranslate 先使用本次调用的显式 model_slug，继而数据库保存的默认模型，再经原生 `slytranslate_default_model_slug` 过滤器处理注册表 fallback。P1 候选在空配置时选择 Sol，最终 HTTP 过滤器只对正式 Sol 网关 Chat Completions 形成 `gpt-6.2-sol`、`reasoning_effort=xhigh`、`max_completion_tokens=128000`、非流式、至少 600 秒的请求，并检查真实发送参数。显式其他有效模型沿用其他 provider，不能把 Connector provider 顺序当作正式 Sol 的保证。本轮另在真实 WordPress 夹具删除默认模型选项，并设非 Sol provider 优先的生产对应顺序（固定 GLM、备用 provider、Sol），分别复验 P1 的 99 项、147 个模拟生成请求（137 个 Sol）全部通过。生产当前安装流水线仍为 P1 之前版本 2026.12.18.2，旧 Sol High 正式生产验收属于历史事实。P1/P2 未部署，所以不能将当前生产标为 xhigh 已生效。

### WPCode 和公共布局

共有 11 条已发布片段，10 条存在于实际启用自动插入缓存。17733 多语言日历、19367 动态首页使用现有通用能力；19365 分类跳转、20650 列表摘要有缓存中的条件设置；17909 全站薄内容标签 noindex、17917 GA4、17860 百度统计、18205 全站 AdSense 加载脚本。17941 在 after_post 插入广告，实际分支明确判断 zh/en，并包含 www/en Host；未见 ja 分支。18215 中文诗词为已发布但无当前自动插入缓存的片段，需在实际编辑器核对使用位置。18327 属于后台 Code Block Pro 转换。常规日语文章不能直接沿用中文或英文广告位配置。全站旧 header/footer/body 插入选项为空。

活动主题为 Twenty Twenty-Five；旧 Hueman 经典菜单设置仍存在，当前实际导航由 FSE `wp_navigation` 和 TMS 区块管理。中文主菜单 17546、英文主菜单 17551；另外 17749/17750 为小菜单。当前 header template part 17393 使用下拉型 TMS switcher（显示语言名称和旗帜、无对应译文时隐藏）；TMS Menu by Language 只包含 zh/en slot。footer 17746 与 home 17397、archive 17457 有 zh/en visibility，header/home/archive/search/404 等存在明确写死的中文搜索标签。英文菜单数据仍有旧域 /en/ URL，由现有迁移映射支持。上线日语时用原生编辑器为 ja 增加实际 slot 和公共区块，现有 zh/en 数据需保留。

## 3. xhigh 运行条件

| 环节 | 已核实事实及上线判断 |
|---|---|
| PHP CLI | max_execution_time=0，512 MiB memory_limit，默认 socket 60 秒。P1 每次文章入口设 time_limit(0)，每次 HTTP 独立限时。适合隔离长任务，仍须实测总时长与资源。 |
| PHP-FPM | php.ini max_execution_time=600、max_input_time=300；FPM request_terminate_timeout=600 秒，pm.max_children=14，slowlog 3 秒。P1 的 set_time_limit(0) 不能消除 FPM 对整次请求的 600 秒限制。 |
| Nginx | 全局 FastCGI connect/send/read 300 秒；当前 www/en 前台 vhost read 150 秒；独立 admin vhost read/send 600 秒。全局 proxy connect 300、send/read 900 秒仅为 WP 主机代理配置。 |
| Connector | 正式 Sol endpoint 配置 600 秒，P1 请求参数至少 600 秒且 128k completion 上限；标题、摘要、术语、正文等多次调用的总时间可能大于 600 秒。 |
| 独立 OpenAI 网关 | `openai-api.shuijingwanwq.com:8443` 在其他主机，WP 服务器不存在对应 vhost；本轮无法通过现有安全 SSH 入口读取该网关的实际 idle/read/上游重试限制。需获独立只读凭证机制或脱敏配置证据。未进行真实网关请求。 |
| SlyTranslate/WordPress Cron | 生产 DISABLE_WP_CRON=true、没有 Action Scheduler 表。已有 root crontab 每 5 分钟 PHP CLI 调用生产 wp-cron.php，不含 flock 或 timeout 包装。Native get_transport() 仅在 DISABLE_WP_CRON=false 或 AS 存在时启用队列，当前返回不可用。WordPress 默认 Cron lock 60 秒（未另设常量）。P1 worker 使用每 job/post MySQL GET_LOCK(0) 及短结果写锁，记录成功/失败/跳过、取消和重复投递防护。一旦 process 被强制终止，原生单次事件已被取出，不应未经检查自动重新发送付费请求。 |

本地流水线新增显式 `SWQ_EXTERNAL_CRON_ONLY`，在存在独立系统 CLI runner 时用 `DISABLE_WP_CRON=false` 配合 `SWQ_EXTERNAL_CRON_ONLY=true`，移除 WordPress init 上的自动浏览器 spawning hook；保留 SlyTranslate 原生 schedulers、Cron event 存储及独立 CLI runner。隔离站点实际验证 get_transport=wp_cron、没有 init/shutdown spawn，P1 实际 Cron event 与 worker 测试也通过。本轮没有改变生产常量或任务。上线前将已有 CLI cron 加上独立进程互斥（例如经批准的 flock 包装），保持定时任务串行，避免长作业跨 5 分钟重叠。以小批次和实际 API 用量记录观察运行时长；admin 同步仅用于确认可在 FPM/代理上限内完成的短操作。网关需核实 upstream 读超时与实际一次请求 SLA，针对长单次 HTTP 调用调整对应组件，后台 CLI 承担多次长请求的总时长。保持 xhigh；不自动降级或失败后重发。

官方模型能力确认标准上下文 105 万 tokens、最大输入 922k、最大输出 128k，推理计量包含于输出；128k 为单次请求的容量上限。标准短上下文价格见 [Sol 模型](https://developers.openai.com/api/docs/models/gpt-6.2-sol)、[推理模型指南](https://developers.openai.com/api/docs/guides/reasoning)、[上线检查](https://developers.openai.com/api/docs/guides/deployment-checklist)。

## 4. 历史标签审计与 P0 合并预览

快照基于生产实际标签、term_language、term_translations 序列化映射和物理关系，以及文章—标签关系。Python 脚本只按目标语言、存储名称精确分组，并单独检查成员一致性。没有对标签执行翻译、语义相似度推断或生产写入。

| 指标 | 实测数量 |
|---|---:|
| 中文 / 英文 / 总标签 | 9,862 / 9,871 / 19,733 |
| 无语言或语言多重归属 | 0 |
| 相关翻译组 | 9,870 |
| 完整有效 zh+en 组 | 9,861 |
| 有效单成员组 | 2 |
| 序列化映射与实际物理关系不一致 | 7 |
| 完全无翻译组 | 2（英文 ID 39664、41855） |
| 英文精确同名冲突组 | 57（117 个标签，54 个双候选组、3 个三候选组） |
| 完整有效双语组名称完全相同 | 5,375 |
| 英文名包含 CJK 字符，仅候选复核 | 83 |
| 标签—文章关系 / 已发布关系 | 35,236 / 35,217 |
| 相关文章对象数 | 3,169 |
| 跨语言错误文章标签关系 | 0 |

7 个异常 group 的 taxonomy ID（快照键）为 17240、39593、39595、41836、41838、41840、41876，存在声明了对方成员但其物理归属缺失或属于其他组的问题。单成员组和完全无组并不自动等于重复标签；同名跨语言标签（例如技术术语）可以合法存在，CJK 特征也不属于重复判定标准。生产没有保存的 SlyTranslate glossary，未获得权威的逐标签正式中英译名表，因此不能确认剩余疑似占位标签或不同名称关联的译名准确性。先获取经过确认的目标名称，再依据 P0 规则处理。

真实 P0 preview 验证：在专用本地 MySQL 库 `swq_p2_tags` 重建全部公开 tag_id、term_taxonomy_id、语言及映射、35,236 条关系、文章 ID/状态/语言。文章内容为合成占位数据；生产正文和作者数据未导入。隔离 Polylang 配置采用实际生产域名与 permalink，以便 P0 通过真实 WP API 生成历史 URL；该夹具禁止外部 HTTP、只通过 CLI 运行。导入事务、快照 SHA-256 标识及重跑保护已经验证，重复预览输出与首次逐字节一致。调用 P0 `SWQ_Multilingual_Relations::preview_merge()` 生成候选计划，未执行任何计划。

- 57 个精确冲突集合形成 60 个两两候选，其中 **57 个预览成功（54 个名称集合）**、3 个因 `swq_ml_group_invalid` 被拒绝（Placeholder Protection、Token Validation、Translation Stability）。三候选集合必须按中文基准逐个执行并重新预览后续计划。
- 成功计划的候选删除 ID 去重共 114 个，涉及 265 个去重文章对象，输出 58 条非同 URL 跳转（www 57、en 1）。同真实 URL 的标签复用无需生成自跳转。没有删除标签或修改现有关系。
- 示例 “1 core 2G server” 保留 zh 38254 / en 38313，迁移 zh 38277 / en 38311 的文章关联。英文标签同 Slug 是 URL 相同而非业务判定依据；真正触发预览的是英文名称相同，中文最小 term_id 决定整组合并方向。
- 现有 Nginx 标签规则 3,886 条（302 条 /tag/，3,584 条 /en/tag/），3,871 个不同来源模式，11 个重复来源模式（同目标），按字面精确检查无自跳转或目标再次成为旧来源。一个新预览来源 /tag/代码审查 与历史规则重合，目标一致 /tag/code-review/。当前映射只对 www/裸域执行历史迁移，ja Host 不会自动套用 zh/en 跳转；实际生产清理需再检查 Nginx、应用级 P0 301 与 CDN 顺序及正则边界。

可复核文件为本地忽略目录 `production-inventory-final.json`、`tag-audit.json`、`tag-merge-previews.json`、`cron-and-redirects.txt`。这些文件包含公开生产 ID、标签名及关联，未随 Git 提交。后续生产批次仅由授权的正式 P0 入口按当前实时数据库状态重新预览，优先修复异常组并验证迁移、全语言关联和真实历史 URL。不人工猜测删项。

## 5. 日语公共能力及域名

| 配置 | P2 决策/验证 |
|---|---|
| 项目 Locale | ja-JP |
| Polylang slug / WordPress locale | ja / ja（日本語）；Yoast 输出 ja_JP，hreflang 输出 ja。实际加载官方 WordPress 7.2 日语语言包和 Twenty Twenty-Five 1.5 日语翻译包。 |
| 目标站点 | https://ja.shuijingwanwq.com/；中文 www / 英文 en 与原路径体系继续使用。 |
| 站点品牌和简介 | 建议品牌“永夜”，日文简介“解決する価値のない問題も、学ぶ価値のない技術もない！”；已在夹具配置并验证，正式文字等待审核。 |
| DNS / 证书 / Nginx | 实际 www/en/裸域同一 vhost，当前 www 证书 SAN 只覆盖 www/en/裸域，有效至 2027-02-04；ja 无现有 vhost、快照 IPv4 无解析；AAAA 记录和实际 CDN 控制台尚未核实。正式上线新增 ja DNS 和 CDN origin 路由、覆盖 ja 的有效 HTTPS 证书、扩展同一 WordPress vhost 或等价配置、验证 SNI、重定向及独立管理域，不改变现有两站。 |
| 独立管理域 / 媒体 | admin-domain MU 动态从 Polylang 配置发现语言 Host；媒体 uploads URL 为 https://media.shuijingwanwq.com，独立公共资源。夹具设置三个前台 Host 和独立 admin/media Host，实际 admin_url 和 uploads URL 检查通过。现有 Nginx 前台后台路径重定向 map 可随同一 vhost 复用。 |
| 内容体系 | 用实际 Polylang/P0 原生能力建立两级分类、正式名称日语标签复用和三语关联、系列翻译描述与分组。P0/P1 原有四语言媒体关系和人工 alt（包括明确空值）保护复验通过。P2 实际建立三语特色附件复用同一物理 PNG，前端图片和图片 Sitemap 指向共享媒体域，日语手工 alt 保留，独立媒体 Host HTTP 200 返回实际 68 字节 PNG。 |
| 公共导航及页面 | 真实 TMS menu by language slot、visibility、switcher、WordPress wp_navigation、FSE 模板、Polylang PLL_MO 站点名/简介及 about/privacy 三语页面实际建立。日语搜索标签、页脚及 menu 文本输出正确，不串到 zh/en；无日语译文的中文单篇不显示错误 hreflang 或语言切换入口。使用生产同款 dropdown/旗帜配置复验。 |

TMS 1.1.0 实际只附带 ca、de_DE、en_US、es_ES、fr_FR、it_IT、pt_PT 语言包，日语页面的切换器原先输出英文无障碍标签。P2 新增标准 WordPress 全局插件语言目录的 `site-languages/plugins/tms-extensions-polylang-ja.l10n.php`，提供日语语言选择、当前语言、无译文提示和预览 4 个字符串；未修改第三方插件安装文件，原生加载已确认。实际 ja 站点的 aria-label 从 Languages 变为 言語，无译文日语文章显示日语提示；zh/en 输出保持原有内容。正式上线随批准文件部署至 `wp-content/languages/plugins/`，插件升级核对 gettext msgid。

公共布局使用生产实际主题和 TMS/Polylang 版本，在隔离 DB 中建立代表性区块与受控内容，并读取真实前端输出；并未复制生产整个站点、真实栏目或完整日语文案。日语菜单正式扩展时，在 Site Editor 建立日语 wp_navigation（遵循现有菜单树、每个页面和分类使用其真实译文 ID 和当前目标 Host，不能复制旧 /en/ URL），增加 header 17393 的 ja slot、footer/home/archive 的 ja visibility，按实际 search/header/404 等模板补充日语搜索文字。约 17 个主菜单项、约 2 个小菜单项，低频编辑器配置保留人工验收，后续语言使用相同数据映射。关于页中文 ID 9313 / 英文 9730，隐私 8034 / 20110，服务介绍 18983 / 18987；先建立正式日文内容草稿、校验全部三语关系，再调整菜单与可见性。现有 WPCode 中文诗词等公共文本由编辑器核对语言可见性，不复制中文到每个语言。

### 系列历史顺序根因及自动化

生产历史系列有 52 个纳入审计的系列，1 个（term_id 37584）有 4 篇已发布、4 个部分编号但仅 3 个不同编号，需独立维护核验。实际 PublishPress 3.2.1 的原生 `set_series_order()` 按发布时间/已有部分编号 append；P0 映射系列关系和分组，并不会复制历史顺序。日语历史文章乱序发布时，系列顺序可以倒置。本轮在真正的 WP 夹具先发布第二篇后发布第一篇复现，新增明确预览和批准后的修复入口：

```sh
wp swq multilingual series-order <source-series-id> --target=ja --user=<id>
wp swq multilingual series-order <source-series-id> --target=ja --plan=<preview-id> --user=<id>
```

实际 WP-CLI 预览及幂等应用另行验证，源文章 ID 顺序 [16, 17]、日文目标 [20, 21]，状态 verified（series-order-cli-preview.json / series-order-cli-verified.json）。源 series 必须具有有效、无重复的原生编号。依据源已计数文章顺序与 Polylang 已验证关系，仅将目标已计数（已发布/原生定义可计数）且属于目标系列的译文按相对顺序连续编号，缺译文允许跳过；存在目标独立外来文章、缺失系列关系或不明编号时拒绝。预览记录源序列、目标当前部分及预期顺序，plan SHA-256 过期则重新预览。通过 PublishPress 原生 `set_series_order` 修改并逐项检查，重复执行幂等，遇到中途失败可按最新状态重新预览；原有中文及英文顺序保留。正式生产执行前维护窗口避免同一目标系列被编辑器并发调整。常规批量按源顺序发布，历史乱序用此工具。

### 实际页面缓存缺陷

P0 已支持跨 Host 对象缓存 generation 失效，真实 W3TC 2.11.1 Disk Enhanced 测试却发现已缓存的中文页面在新日语译文从 draft 转 publish 后仍旧缺少 hreflang。原生 W3TC 清理目标文章、本语言首页，源文章页面不会因其翻译公开状态改变而自动清理。P2 在唯一缓存兼容仓库增加两个窄范围钩子：正式翻译关系保存后清理相应已发布文章的真实 permalink；进入或离开 publish 状态时清理其他已发布语言成员的 permalink。沿用 `w3tc_flush_url()`，现有 group generation 与术语缓存策略继续生效。

验证中实际 www/en 缓存目录的 active HTML 立即被移动为 W3TC 的 _old；原生旧页最多服务约 30 秒，之后重新生成。三语发布和撤回分别验证 www/en 原有页面，日文页面的 zh/en/ja alternates，以及重建后磁盘 HTML。15 项真实缓存生命周期检查通过。采用该原生宽限期，CDN edge 缓存依独立 CDN 策略另行处理。

## 6. SEO、缓存、广告及统计

| 能力 | 当前已验证事实 / 待人工授权事项 |
|---|---|
| Canonical / hreflang / OG | 三 Host 实际 HTML 的 Canonical 自指、zh/en/ja reciprocal hreflang，HTML lang=zh-CN/en-US/ja、OG locale=zh_CN/en_US/ja_JP；无对应译文时仅输出真实对应关系。 |
| Sitemap | Yoast 各语言独立 /sitemap_index.xml，post/page/category/post_tag/series/series_group sitemap 只包含各自 Host；三域文章与分类/标签/系列 archive 实际 200。上线提交 ja Sitemap 至 Search Console，核对 robots、索引、真实 canonical，按准备状态再公开。 |
| 页面缓存 | 生产 W3TC Disk Enhanced file_generic，SSL/home true，query cache=false、reject logged=true、purge terms=false；本地实际启用 Disk Enhanced，www/en/ja 各有独立 HTML 缓存文件目录，加强后的 223 项 HTTP 断言在无页面缓存、启用缓存后的两轮分别通过，另测实际媒体文件 HTTP 200；新增 TMS 日语语言包后真实 W3TC 235 项检查连续两轮通过。 |
| 对象缓存 | 生产 W3TC Redis。P0 精准关系 group invalidation 实际 Redis 7 个 group × 4 个 Host 全部通过；新发布/撤回的文章页面精准失效已通过上述真实 HTTP + 磁盘文件复验。 |
| CDN | WordPress W3TC 的 CDN integration 当前禁用；外部 CDN 通过各 Host DNS 接入。ja 新 Host 需 CDN 控制台配置、源站证书验证、按 Host+URI 的缓存键、HTML/REST/admin/预览/登录 bypass、语言页精准刷新、静态媒体共用，启用之前核验 zh/en 的 HIT/MISS、Cookie 与 purge。实际 CDN 账户、边缘规则和网关未访问。 |
| AdSense | WPCode 18205 已全站加载；17941 当前按 zh/en 判断，ja 未配置日语广告位置。站点审核批准后由编辑器按当前日语布局增加日文广告位、检查移动端/桌面与代码块位置；先验证广告禁用状态，避免未验收页面直接商业化。生产 ads.txt 实际 1 条 Google 记录；如日语继续使用同卖方/账号，根域授权记录适用，确认根域可抓取、现有重定向及 ja/ads.txt 共用路径。仅当卖方/账号不同才需要单独 subdomain referral。[Google ads.txt FAQ](https://support.google.com/adsense/answer/9785052/ads-txt-faqs) |
| 隐私消息 | 登录 AdSense Privacy & messaging，在已批准根域消息上选择日语支持，检查日语隐私政策 URL、同意及广告/统计加载行为；已批准根域消息通常覆盖同根子域。实际账户状态和消息发布未验证。[Google 站点与消息](https://support.google.com/adsense/answer/14223868)、[Privacy & messaging](https://support.google.com/adsense/answer/10924669) |
| GA4 | 17917 全站片段无语言判断。沿用现有 GA4 property/web stream，利用 hostname、页面语言与 page_location 看三站数据，核对 consent、相同 cookie domain、防 self-referral 及必要 cross-domain 设置、DebugView 实测一次导航不重复归因。[Google Analytics 跨域测量](https://support.google.com/analytics/answer/10071811) |
| 百度统计/PVC | 17860 为全站脚本，日语 Host 需在现有账户核对是否授权、统计过滤和实际网络行为。生产 Post Views Counter 1.8.3 启用，16:28:53 的补充只读快照核实 counter_mode=rest_api，计数类型 attachment/post/page；与 REST nonce cache compat、most-viewed 查询优化配套；后者保留 Polylang 原查询 JOIN/WHERE。待真实日语 public page 检查 REST 计数、相同 post_id 一次计数及按语言热门文章列表，无账户操作。 |

## 7. 真实日语验收样本及费用（待授权）

上一次 Sol High 真实生产验收使用的 28359–28362 为非公开合成草稿，当前在 trash，不能当作现存正式原创文章样本。根据本轮生产 SELECT 到的公开中文文章选择三篇，覆盖短文、复杂 Gutenberg/图片/代码与长技术文，同时检验正式关联；样本数量保持最小。

| 样本 | 真实源属性 | 输入 tokens 估计（总任务） | 输出 tokens 估计（含推理） | 标准费用估计 |
|---|---|---:|---:|---:|
| [9448 在 VS Code 中 Go 报错 main redeclared](https://www.shuijingwanwq.com/2026/04/08/9448/) | 正文 1,110 字符、5 块、6 标签、有特色图片 | 8k–16k | 8k–25k | $0.096–0.282 |
| [16915 Ubuntu 26.04 Flameshot 全局截图](https://www.shuijingwanwq.com/2026/06/10/16915/) | 8,153 字符、26 块、代码/图片/系列/7 标签/特色图片 | 15k–30k | 15k–45k | $0.18–0.51 |
| [13834 Ubuntu 26.04 Fcitx5 输入法](https://www.shuijingwanwq.com/2026/05/28/13834/) | 20,873 字符、60 块、代码/图片/系列/10 标签/特色图片 | 22k–42k | 25k–70k | $0.294–0.784 |
| 合计 | 3 篇 | 45k–88k | 48k–140k | **$0.57–1.58** |

这是预算情景估算，包含正文、标题、摘要、缺失术语和媒体字段各自请求的提示词/推理开销；已有术语或人工文本可复用。依据 [2026-12-18 实测](openai-sol-production-acceptance-20261218.md) 的短/长正文请求分别 2,693/10,500 输入及 276/7,687 完成 tokens（High），以及官方短上下文标准非缓存输入 $2/百万、输出 $10/百万（含推理），额外留出 xhigh 和辅助字段的用量范围。xhigh实际推理时间及 tokens 尚无生产实测，估算不是费用上限；单次最大 128k 输出 token 的标准输出费用 $1.28，具体任务还可能有多个独立调用，网关账单/Tier/缓存实际结算需核实。样本统一 `gpt-6.2-sol / xhigh`，按顺序单篇、草稿先行。开始前确认授权的预算阈值、实际媒体/SEO/术语缺失字段数，执行一次获批的真实短样本，核对用量与耗时，再逐一执行后两篇。

机器验收：标题/摘要、Gutenberg/HTML/代码/短代码/URL/联盟参数、原文及既有译文状态、三语关系和媒体文件 URL、分类父链/标签名称精确规则/系列顺序/SEO 字段，实际请求参数、推理 tokens、用量、失败退出、总耗时。人工日文验收：自然标题与摘要，敬体/常体一致，术语、技术命令含义、文化适配、忠实性和阅读节奏；校对媒体说明与公共页面文字。模拟译文仅证明工程结构和数据关系通过，实际日语质量尚待验收。

## 8. 实际工程验证与复现

专用回环 MySQL 8.0 容器含 `swq_p0`、`swq_p2_site`、`swq_p2_tags` 三个隔离库，专用回环 Redis 7.2；WordPress 文件位于 `tmp/p0-baseline`、`tmp/p2-site`、`tmp/p2-tag-fixture`，使用 P0 已建立的 `tmp/p0-php` PHP 扩展 wrapper。P2 夹具由真实 WP 源码和上述版本插件、官方语言包组成，专用空密码本机 DB 测试账号、WP_ENVIRONMENT_TYPE=local、WP_HTTP_BLOCK_EXTERNAL=true、预初始化 pre_http_request 网络拒绝及测试邮件拒绝；P2 站点设置外部 Cron 模式，tag fixture 强制 Cron disabled。隔离 PHP web server 仅监听 127.0.0.1:8765，用自定义 Host 访问 www/en/ja.swq-p2.test，无法向生产发请求。夹具脚本要求 marker 和专用 DB/loopback 保护。

```sh
# 先准备独立本地源码目录、数据库、上述 wp-config.php 和 .swq-p2-fixture marker。
# p2-site 含实际主题、Polylang、SlyTranslate、PublishPress、TMS、Yoast、W3TC，
# 以及 P2 两份 MU、缓存兼容、admin-domain、现有必要 MU。
# p2-tag-fixture 仅需实际 WP、Polylang 和关系 MU。
for fixture in p2-site p2-tag-fixture; do
  for mode in install activate languages refresh; do
    tmp/p0-php tests/prepare-p2-fixture.php "tmp/$fixture" "$mode"
  done
done
# 生产只读快照文件通过既有 SSH 安全机制流入本地。
ssh -o BatchMode=yes aliyun '/usr/local/php/bin/php -d display_errors=0 -d log_errors=0' < tools/p2-readonly-inventory.php > tmp/p2-audit/production-inventory-final.json
python3 tools/p2-tag-audit.py tmp/p2-audit/production-inventory-final.json > tmp/p2-audit/tag-audit.json
tmp/p0-php tools/p2-tag-preview.php tmp/p2-tag-fixture tmp/p2-audit/production-inventory-final.json tmp/p2-audit/tag-audit.json > tmp/p2-audit/tag-merge-previews.json
tmp/p0-php tests/p2-site-integration.php tmp/p2-site | tee tmp/p2-audit/site-integration.log
# 本地 php -S 127.0.0.1:8765，以 tmp/p2-site 为 docroot，非静态 URL 路由至 index.php。
python3 tests/p2-site-http.py tmp/p2-audit/site-integration.log --evidence-directory tmp/p2-audit
# 本地 W3TC 插件激活并设置 pgcache.engine=file_generic，pgcache.enabled=true。
python3 tests/p2-site-http.py tmp/p2-audit/site-integration.log
python3 tests/p2-site-http.py tmp/p2-audit/site-integration.log
python3 tests/p2-cache-http.py "$PWD/tmp/p0-php" tmp/p2-site
# 既有 P0/P1 真实夹具，P2 外部 Cron-only 设置，固定 Connector 测试配置。
tmp/p0-php tests/multilingual-integration.php tmp/p0-baseline
tmp/p0-php tests/p1-pipeline-integration.php tmp/p0-baseline prepare
tmp/p0-php tests/p1-pipeline-integration.php tmp/p0-baseline
# 删除隔离库的 slytranslate_model_slug 选项后，模拟生产未设置默认模型。
tmp/p0-php tests/p1-pipeline-integration.php tmp/p0-baseline
# 进一步模拟生产 provider 排序（Sol 放在最后）。
tmp/p0-php tmp/p0-wp-cli.phar --path="$PWD/tmp/p0-baseline" --url=http://zh.swq-p0.test option update ultimate_ai_connector_provider_order '["glm-5.3","fixture-chat","gpt-6.2-sol"]' --format=json
tmp/p0-php tests/p1-pipeline-integration.php tmp/p0-baseline
for f in ../wordpress-polylang-w3tc-cache-compat/tests/*-test.php; do tmp/p0-php "$f"; done
bash ../wordpress-polylang-w3tc-cache-compat/tests/page-cache-snapshot-test.sh
tmp/p0-php -d extension="$PWD/tmp/p0-php-ext/extracted/usr/lib/php/20250925/igbinary.so" -d extension="$PWD/tmp/p0-php-ext/extracted/usr/lib/php/20250925/redis.so" ../wordpress-polylang-w3tc-cache-compat/tests/redis-generation-integration.php tmp/p0-baseline 127.0.0.1:32770
```

| 结果 | 证据（本地忽略目录 tmp/p2-audit） |
|---|---|
| 21 项真实 WordPress P2 业务断言 | site-integration-final.log |
| 223 项真实前端 HTTP 断言 × 3 轮（缓存关闭/开启第一轮/开启第二轮），再补测共享图片实际 HTTP 200 | site-http-final.log、site-http-w3tc-final-first.log、site-http-w3tc-final-second.log |
| 最终语言包、日语独立单语页面、真实共享图片下载与无障碍文本，235 项实际 HTTP × 2 轮 | site-http-pack-first.log、site-http-pack-second.log |
| 15 项真实发布、撤回、跨 Host Disk Enhanced 精准失效断言 | cache-translation-visibility-final.log |
| 60 个实际 P0 标签候选预览（57 prepared + 3 明确阻断） | tag-merge-previews-final.json、tag-merge-previews-repeat.json（cmp 通过） |
| P0 102 项，固定术语调用 13 次 | p0-regression.log |
| P1 99 项 × 3 轮，每轮 147 次捕获请求、137 Sol（其余 GLM/其他供应商），包含生产默认选项缺失及非 Sol 优先 provider 顺序 | p1-regression.log、p1-production-default-regression.log、p1-production-order-regression.log |
| 缓存 repo 6 个 PHP 套件、snapshot shell 套件，真实 Redis 7 组四 Host | cache-*-test.php.log、cache-page-snapshot.log、w3tc-redis.log |

P0/P1 的四语言 post/term/media 物理关系、中文基准标签整组合并、精确名称/Slug 隔离、失败与恢复、结构保护、状态/人工媒体文本和真实模型请求断言都实际通过。API Mock 调用不产生费用。

## 9. 生产上线阻断与具体授权

只读 SHA-256 核对 P1 已记录的生产 12 个 PHP 文件及旧标签脚本，当前生产流水线仍为 `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88`、缓存兼容仍为 `614a4f9724fd8f5bdde9cf81ca5d0b992c654c1d0532d65432c872e13fcdd7b9`、sanitizer `069b7e83545d2790292abb730fb595df8fb7d71d7d0fd564ffe71152684144d8`，共享关系 MU 生产仍不存在。与 P1 实际已安装文件一致。没有执行生产数据库、生产缓存、文件、DNS、CDN 或服务写入。生产正常运营可继续产生用户访问与定时任务活动，不能把哈希核对外推为全站业务数据库停止变化。

待批准候选文件清单（本地路径均相对于 `/home/wangqiang/code/wordpress-ai-translation-pipeline/`，生产路径均相对于 `/data/wwwroot/www.shuijingwanwq.com/`）：

| 本地候选 | 生产目标 | 本地 SHA-256 |
|---|---|---|
| `swq-ai-translation-pipeline.php` | `wp-content/mu-plugins/swq-ai-translation-pipeline.php` | `fc360022e35cb5ac09980d1d5e71d9ec50bd714514db15d6a5218419e8ed49d5` |
| `swq-multilingual-relations.php` | `wp-content/mu-plugins/swq-multilingual-relations.php` | `5e9da1716cdfb0d90d098467cc40786725a22877d055e94a02cb090c902b295f` |
| `../wordpress-polylang-w3tc-cache-compat/src/polylang-w3tc-cache-compat.php` | `wp-content/mu-plugins/polylang-w3tc-cache-compat.php` | `9fe35be1efaa8e4b53f8be09826884c53f37bc5bf55c5bb2419966e0568621e5` |
| `../wordpress-blog-link-sanitizer/swq-blog-link-sanitizer.php` | `wp-content/mu-plugins/swq-blog-link-sanitizer.php` | `3eb875ab99d3c8ab05dec847621173bd5561a1dca1c80bb7b8c573f6bcec346a` |
| `site-languages/plugins/tms-extensions-polylang-ja.l10n.php` | `wp-content/languages/plugins/tms-extensions-polylang-ja.l10n.php` | `e7abc0d95922516d6ef972c4e4f3efde3846e380831f5fbfcf98f1bde930ca8c` |
| `polylang-batch-zh-to-en-tags.php` | `polylang-batch-zh-to-en-tags.php` | `6d56f78a4b1f2b13fed3e3d17fa90e9a2fd75fa13f175cd5dd50eae12ada2b4f` |
| `../tag-merge/php/merge-tags.php`、`../tag-merge/php/fix-en-chinese-tags.php` | 对应根目录旧入口 | `c13efb328a6342ee80bac2547d8f9c5bfeac34ca824d4050b20f00808d527b73`（两文件相同） |

该清单仅用于冻结候选，真正部署前按最新生产差异和用户明确批准范围再次核对。测试脚本与审计器仅供本地使用。

后续分批授权顺序：

1. 独立生产只读访问网关配置与 CDN/广告/统计控制台状态。先确认 Sol HTTP 全调用链 idle timeout、上游配额/计费、生产 API key 权限及不重试策略，仍不输出凭据。
2. **单独部署授权**用于协调 P0/P1/P2 MU Plugin 及旧标签维护入口的必要生产更新。部署前列出每个本地和生产绝对路径、SHA-256、实际 diff、依赖版本；备份原有文件及新文件不存在的状态、权限/owner；先备份数据库（含 term/post 关系、选项、WPCode、FSE、template、Yoast meta、缓存配置）及 Nginx 公开规则。依 AGENTS.md 按批准文件逐一上传、语法与 SHA 核验。先做中英文回归和草稿状态验证，保留原文件恢复方式。P2 本地语言包也需纳入明确批准清单，部署至 WordPress 全局插件语言目录。
3. **独立运行配置授权**用于外部 Cron 常量组合、CLI runner 互斥和网关针对性的超时调整；生产 Nginx/PHP 配置按实际需要与批准范围修改，记录原值、备份、验证及回滚方式。不启用自动发布。
4. **独立日语域名及站点配置授权**用于 DNS、CDN、证书/Nginx、Polylang ja/语言包/公共菜单/页面/站点文本/SEO。当三域 HTTPS、Host 隔离、媒体/admin、所有语言 href/sitemap 实际确认后才开放索引。回滚保留 zh/en 域和 URL，不删除已有语言数据；关闭新域入口并恢复配置需另行明确。
5. **逐批真实翻译及费用授权**用于按第 7 节的预算和样本顺序调用 Sol xhigh，输出草稿并人工验收。最初日语站点内容不足时不急于启用广告和自动发布。
6. **独立历史标签清理授权**用于先修复 7 个实际翻译组异常、获取正式目标译名，再使用 P0 精确预览计划；逐批数据库备份、关联完整性验证、301 跳转与 CDN 失效、可恢复 journal。57 个 preview 属于只读快照的工程证据，实时生产关系及 URL 必须重新核对后才能执行。
7. **独立商业化控制台授权**用于新增日语广告位、根域隐私消息/日语、GA4/百度统计/文章浏览量实际确认、Search Console；带原配置截图/备份以便恢复。实际日语翻译质量及商业化流量数据尚未验收。

P2 本地源码冻结，不执行生产部署。
