# 多语言 P0 共享基础设施改造

日期：2026-12-20（Asia/Shanghai）。阶段：**本地副本修改完成**。未部署、未执行生产历史标签清理、未启用自动发布翻译。

## 1. 实际基线与根因

生产仅通过 SSH 只读下载 WordPress 核心及指定插件的公开安装源码至忽略目录 `tmp/p0-baseline`。没有复制生产 `wp-config.php`、数据库、上传文件、模型配置或认证信息。测试配置是新建的本地配置。

| 基线 | 版本 / SHA-256 |
|---|---|
| WordPress | 7.2 |
| Polylang | 3.9.3 |
| SlyTranslate 插件头 | 1.11.4（内部 `Plugin::VERSION` 在此版本仍为 1.11.0） |
| SlyTranslate `inc/PolylangAdapter.php` | `00cecb4ca1ed349235cd7192b396cd4a7b8bf7652b918a4ee2b103b8914bc21b` |
| SlyTranslate `inc/TermTranslationService.php` | `3355351161f571572f864527b6b356864bc67f803899d42ca5e7b0c2a270319a` |
| Polylang `src/translated-object.php` | `3b9c478e2ca01e3ca047453c7448836014a6a69639082467faf9c0d8a242be10` |
| 正式生产 AI 流水线 `2026.12.18.2` | `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88` |
| W3 Total Cache | 2.11.1 |
| PublishPress Series | 3.2.1 |

Polylang `PLL_Translated_Object::save_translations()` 根据完整映射解除旧组中缺失成员。SlyTranslate `PolylangAdapter::link_translation()` 只提交源与目标语言；`relink_post_translations()` 原样提交调用者的映射。原生 `TermTranslationService` 仅保留源组映射，未合并既有目标组。Polylang 的 `CRUD_Posts::translate_term()` 还可能在错误语言的标签被赋给文章时复制源名称。共享流程在赋值前已经解析目标术语，并在本组件受锁保护的写入过程中阻止此隐式复制分支。旧标签同步脚本直接创建同名称、同 Slug 的源词占位记录并提交本次目标映射。`tag-merge` 的历史 Go 流程以名称和 Slug 混合建立索引，PHP 脚本按中、英两个成员分别删除。旧 Nginx 生成器固定 `/en/tag/`，与实际多域名架构存在冲突。

WordPress `wp_insert_term()` 的最后一次唯一性检查可能以成功数组返回既有 ID。Polylang 的 `translated-term.php::insert()` 对成功返回 ID 无条件调用语言赋值；因此共享逻辑采用 WordPress `created_term` 事件确认确实新建的对象，再通过 `pll_set_term_language()` 分配语言。显式 `term_exists` 以及成功返回既有 ID 两条路径均重新查验真实目标语言/名称，禁止重设既有标签的语言。

生产 W3TC 2.11.1 的 `Cache_Base::_get_key_version_key()` 不包含 Host，`get_item_key()` 包含 Host。以前的 `cache_results=false` 可以避免 WP_Term_Query 的旧结果，仍可能读取旧的 Polylang 关系 ID 或缓存中的翻译组描述。共享逻辑仅以只读 SQL 核对真实组/语言行，针对本次关系及组 term ID 清理当前 Host 对象缓存，然后以公开 API 保存并验证。没有 SQL 直接插入、修改或删除业务对象。

## 2. 代码归属和入口

- `swq-multilingual-relations.php`：唯一的动态语言完整映射、精确标签名称、合并规则、权限、日志、恢复和跳转实现。使用 MySQL Advisory Lock 序列化本组件的写操作。合并计划记录保留/删除 IDs、成员原始名称与 Slug、文章原标签集合、真实旧与新 URL。先添加保留标签、验证既有标签，再保存完整关系、记录跳转和别名，最后删除并复核。非参与标签通过 WP 追加/删除单项 API 保持。合并期间通过 Polylang `pll_copy_taxonomies` 局部停用标签跨文章同步，避免在主动迁移期间改写其他译文的标签；结束后恢复。
- `swq-ai-translation-pipeline.php`：局部增加附件组鲜读、锁、完整映射验证及缓存通知。保留原有正文保护、字段提示词、模型请求、草稿和图片处理策略。
- SlyTranslate 使用 `slytranslate_adapter_candidates` 正式扩展点，在现有 Polylang adapter 上补全关系与术语预检，文章主体仍由父 adapter 创建。采用原生 `TranslationRuntime::translate_text()` 及模型覆盖机制。当前 1.11.4 的原生术语服务直接静态调用，未提供“已翻译名称之后、创建之前”的可替换钩子；通过 `wp_register_ability_args` 和 `rest_endpoints` 仅更换原生 `ai-translate/translate-terms` 的执行回调，复用原生输入、权限、模型选择和结果协议。原生输出 schema 把 error 声明为 string 又返回 null，已将相应字段调整为 string/null 使真实 ability 可执行。父 adapter 的旧静态自动创建分支不再用于共享流程。
- `polylang-batch-zh-to-en-tags.php`：本地替换为直接退出的退役入口，不加载 WordPress。`tag-merge` 对应的三份旧 PHP 入口和旧 Go 匹配程序也安全退出，保留历史 Git 版本。新 Go 导出器只消费完成的合并日志，输出独立 Host + URL 路径 Nginx map，检查冲突及重定向循环。
- `wordpress-polylang-w3tc-cache-compat`：新增两个共享事件的处理器，request-end 精确缓存组失效；合并成功后通过 `w3tc_flush_url()` 清理受影响的保留/被删除归档及已发布文章 URL。现有分类/标签/系列的全站 flush 抑制仍保留。未改变 CDN 规则。
- `wordpress-ai-excerpt-backfill`、`wordpress-blog-link-sanitizer`：各自独立职责维持，未修改。

正常译文保存入口先使用当前源对象全部语言，预检术语映射。新标签必须取得非空正式译名，按 WordPress 正常保存后的名称字节相等且目标语言相同查找；不把 Slug、语义、大小写折叠或汉字检测作为业务匹配条件。若 WordPress 底层排序规则报告冲突但没有精确匹配，则返回错误。分类递归按父分类先行创建，已有不正确父层级的映射需要审查。日常新标签可自动通过共享解析器；其他缺失术语遵循 SlyTranslate 现有 opt-in，未启用时缺失映射明确失败。已有有效关系直接复用，不重复调用模型；显式提供的正式名称与已有名称不符时报告历史数据待修复。没有启用自动文章发布。

### 合并规则和 CLI

中文 `zh` 是合并保留方向的业务基准。显式指定该中文 ID 优先；否则较小的中文 ID 优先；仅有一方中文成员时该方优先；两方均无中文则停止并报告。按 A 全组方向，重叠语言保留 A，缺失语言采用 B。历史合并需要正式目标语言名称并生成可审阅的完整预览。

```sh
wp swq multilingual translate-terms --taxonomy=post_tag --source=zh --target=ja --user=<id>
wp swq multilingual translate-terms <source-tag-id> --taxonomy=post_tag --source=zh --target=ja --user=<id> --execute
wp swq multilingual merge-tags <left-id> <right-id> --target=ja --name='正式译名' --user=<id>
wp swq multilingual merge-tags <left-id> <right-id> --target=ja --name='正式译名' --user=<id> --plan=<preview-id>
wp swq multilingual resume-merge <plan-id> --user=<id>
```

历史生产 WP-CLI 维护使用明确的 WordPress `--path`、后台 `--url` 和管理员 `--user`。此处的写入模式只允许在经过授权的环境运行。WP-CLI 默认术语预览不调用模型、不写入术语；合并预览不建立新关系或删除标签。计划 ID 与现场数据不一致时拒绝执行，保存失败保留 pending 日志。预览中的原始名称、Slug、文章集合和组成员变化也会拒绝继续删除。完成日志可重读，删除旧 term ID 通过映射别名定位保留成员。

## 3. 隔离环境及复现

本次使用本地 PHP 8.5.4（生产此前为 PHP 8.5.12），本机一次性 MySQL 8.0 和 Redis 7.2 容器；WordPress、Polylang、SlyTranslate、PublishPress 及 W3TC 源码为本轮生产版本。禁止外部 HTTP，只有固定术语译文，无付费 API 调用。真实 Polylang 测试数据库 `swq_p0`，使用一个专用前缀，四个模拟域名 `zh/en/ja/de.swq-p0.test`。两个临时容器只绑定本机回环端口。

搭建新的隔离环境的方法：

1. 在项目 `tmp` 或 `/tmp` 新建 WordPress 源码目录。仅放入需要的核心和插件源码，确保没有生产 `wp-config.php`；创建标记 `.swq-p0-test-fixture`。放入当前主仓库两份候选 MU Plugin 以及缓存兼容候选。建立一个简单本地 fixture 主题即可。
2. 创建独立数据库容器，例如 `docker run --rm -d --name swq-p0-test-mysql -p 127.0.0.1::3306 -e MYSQL_ALLOW_EMPTY_PASSWORD=yes -e MYSQL_DATABASE=swq_p0 mysql:8.0 --skip-log-bin`，通过 `docker port` 查出随机回环端口。生成仅供此实例使用的 `wp-config.php`，DB_NAME 为 `swq_p0`、DB_HOST 为 `127.0.0.1:<port>`、使用本地测试用户名及空密码；WP_ENVIRONMENT_TYPE 为 `local`、WP_HTTP_BLOCK_EXTERNAL 和 DISABLE_WP_CRON 为 true、WP_HOME/WP_SITEURL 为 `http://zh.swq-p0.test`，自行设置 WordPress 目录和表前缀。测试 PHP 需加载 MySQL、mbstring、XML、DOM 和 cURL 扩展。测试 Redis 需 Redis PHP 扩展。本次扩展通过 apt 下载到忽略目录并解包后用 `php -d extension=...` 加载，未安装系统软件。
3. 用实际本地 PHP 执行下列步骤。`refresh` 需要新进程，使真实 Polylang 多域名配置和语言对象缓存同步。

```sh
php tests/prepare-multilingual-fixture.php "$FIXTURE" install
php tests/prepare-multilingual-fixture.php "$FIXTURE" activate
php tests/prepare-multilingual-fixture.php "$FIXTURE" languages
php tests/prepare-multilingual-fixture.php "$FIXTURE" refresh
php tests/multilingual-integration.php "$FIXTURE"
```

`FIXTURE` 是明确标记的本地源码目录。当地 PHP 没有默认扩展时，用本地 PHP wrapper 加载扩展。本次执行的是 `tmp/p0-php tests/multilingual-integration.php "$PWD/tmp/p0-baseline"`。

### 实测结果

**102 项真实集成检查全部通过**，13 次固定术语译文调用，外部 HTTP 被阻止。`tmp/p0-final-integration.log` 保留完整实际输出。关键断言同时使用 Polylang 公共 API 以及直接只读查询实际 `term_relationships` / `term_taxonomy` 中的物理翻译组描述；四语言的每个成员均指向完整映射。还通过直接数据库查询核对受影响文章标签集合，包括未参与合并的标签。

- 新增三/四语言、覆盖现有英文、原生 ClientTranslationWorkflowService 的 prepare/apply、同语言文章组冲突拒绝、两个不冲突组联结、显式语言变更。
- 多层级分类、建立正式目标标签、同名复用、同 Slug 不同名称、不同语言同名、错误 term_exists、Core 成功返回既有 ID、WordPress 实体规范化、共享写入中的隐式复制防护。
- 两个完整标签组（中英文名称不同，日语同名），指定中文基准、较小 ID 基准、仅一方存在中文、双方缺少中文、B-only 德语纳入 A、真实三域名历史 URL。
- 模拟首次删除后中断，验证所有语言的保留标签和其他标签均尚在；resume 继续完成，重复 resume 返回相同完成日志。四语言特色图片真实附件记录复用同一文件，注入旧组缓存仍保留全部成员。
- 原生 WP Abilities 预览以及 SlyTranslate REST 术语接口实际执行。

同一生产 WP-CLI 2.12.0 程序只读复制到本地 `tmp/p0-wp-cli.phar` 并运行，验证默认 `translate-terms` 预览、`merge-tags` 预览后按 plan ID 执行、重复 `resume-merge` 输出相同完成日志。实际 PHP 回环 HTTP 服务验证两个不同 Host 的旧归档 URL 返回 `HTTP/1.1 301 Moved Permanently`，Location 指向对应语言的保留 URL 且保留 `?keep=1`。完成日志保存在 `tmp/p0-cli-merge-completed.json`（全为隔离合成数据）。Go 工具在 tag-merge 已有 Dev Container 镜像、无网络、只读挂载环境执行 `go test ./...` 和 `go run ./cmd/nginx-redirect /tmp/merge.json` 均通过，生成两个 Host 的精确跳转规则候选。

缓存兼容：现有 6 个 PHP 测试及页面缓存快照 shell 测试均通过（含新增回调测试）。真实 W3TC Redis 2.11.1 引擎以四个不同 Host 写入旧对象，管理员 Host 调用对应组的实际 `flush()` 后，用四个新的引擎读取器验证以下七组旧对象全部失效：`terms`, `term-queries`, `post_translations_relationships`, `term_translations_relationships`, `language_relationships`, `term_language_relationships`, `post_tag_relationships`。命令：

```sh
php ../wordpress-polylang-w3tc-cache-compat/tests/multilingual-invalidation-test.php
php ../wordpress-polylang-w3tc-cache-compat/tests/redis-generation-integration.php "$FIXTURE" 127.0.0.1:<redis-port>
```

原流水线回归 13 个入口全部通过：

```sh
php swq-plaintext-structure-test.php
php swq-token-validation-test.php
php swq-adjacent-token-repair-test.php
php swq-tail-struct-token-repair-test.php
php patch/token-normalization-tests.php
php swq-paragraph-run-test.php
php swq-field-assistant-validation-test.php
php swq-glm53-migration-test.php
php swq-glm53-migration-test.php --workflow
php swq-openai-sol-test.php
php patch/featured-image-media-sync-tests.php
php patch/featured-image-sync-tests.php
php swq-blog-link-sanitizer-compatibility-test.php "$FIXTURE" /path/to/wordpress-blog-link-sanitizer/swq-blog-link-sanitizer.php
```

## 4. 未验证范围与升级边界

- 未对生产数据库执行查询或数据写入。生产历史占位标签是否拥有正式译名需要独立的精确名称审计及历史名称更正方案；已有结构正确关系继续复用，给定正式名称不一致时明确报告，不猜测其名称或删除关系。历史异常组、现有生产数据规模与拓扑未在本轮导入测试。
- Polylang 原生管理界面提供显式手工改语言/取消关联功能；其管理端 bulk-edit 全语言模式也有根据同名自动构造映射的分支。本轮自动化入口统一改用共享服务。直接调用第三方类静态术语方法或手工使用旧 bulk-edit 途径不属于新入口，后续上线运营应避免将其作为标签批量维护路径，升级时核对实际调用链。原生 WordPress 编辑器的正确语言标签选择维持现有行为；任意外部插件直接把错语言标签赋给文章时，Polylang 自身的私有复制分支仍存在。共享写入守卫限定于本组件的受锁保护路径，普通独立编辑器操作未做全局限制。
- Polylang 使用了内部模型读取语言 taxonomy 和组 taxonomy、只读检查 3.9.x 物理组行及语言感知的公开 filter。升级时重新核对 `slytranslate_adapter_candidates`、SlyTranslate ability/REST schema、`PolylangAdapter::create_translation`、WordPress `created_term` 与 Polylang 组存储；若存在更细粒度的正式 SlyTranslate 术语 hook，优先迁移到该 hook。无需覆盖第三方插件安装源码。
- W3TC 使用现有缓存组机制，真实 Redis 对象缓存验证已通过，正式生产页面缓存、CDN、Redis 配置和现存 Nginx map 的联动仍需授权后验证。Go 规则候选已验收生成内容，未来应用前需对实际 Nginx 配置进行语法与规则优先级验证。
- 共享锁覆盖 P0 自动化/CLI 的并发写入。独立手工后台、其他插件、直接数据库写入不共享此锁。正式历史批次应使用维护时间窗并禁止同时编辑这些标签；现场变化时保留 pending 计划，必要时结合数据库备份恢复。没有声称任意第三方并发写入可以自动回滚。
- 日语提示词、历史批量翻译、自动发布、正式日语域名、菜单、公共文本、广告、CDN、统计均在本轮边界外。

## 5. 后续生产部署授权及恢复边界

仍需单独获得用户当前消息中明确的生产部署授权。本地候选 → 生产目标（前缀均为 `/data/wwwroot/www.shuijingwanwq.com/`）：

| 本地取件 | 生产目标相对路径 | SHA-256 |
|---|---|---|
| `swq-multilingual-relations.php` | `wp-content/mu-plugins/swq-multilingual-relations.php` | `be83d91efa65a821788110645fb490b3462dbdf3f5fc886f6612d74898258050` |
| `swq-ai-translation-pipeline.php` | `wp-content/mu-plugins/swq-ai-translation-pipeline.php` | `980f6ef9b8a58bffd78921a7c2d2e2550aebce726e41cf503605da9ca60288cf` |
| `polylang-batch-zh-to-en-tags.php` | `polylang-batch-zh-to-en-tags.php` | `6d56f78a4b1f2b13fed3e3d17fa90e9a2fd75fa13f175cd5dd50eae12ada2b4f` |
| `../tag-merge/php/merge-tags.php` | `merge-tags.php` | `c13efb328a6342ee80bac2547d8f9c5bfeac34ca824d4050b20f00808d527b73` |
| `../tag-merge/php/fix-en-chinese-tags.php` | `fix-en-chinese-tags.php` | `c13efb328a6342ee80bac2547d8f9c5bfeac34ca824d4050b20f00808d527b73` |
| `../wordpress-polylang-w3tc-cache-compat/src/polylang-w3tc-cache-compat.php` | `wp-content/mu-plugins/polylang-w3tc-cache-compat.php` | `13e53019a9dd7cdebbf7ab89473502c933239be9488aba8fb593551ee2270dc1` |

部署范围为新共享 MU Plugin、现有 AI 流水线的媒体组相关小范围差异、缓存兼容事件及三份旧入口退役。第三方 WordPress/Polylang/SlyTranslate 插件文件无需上传。需再次核验当前实际生产版本，生成与当前生产文件的 diff，明确本地文件完整路径、版本、SHA-256 和此次获准目标，服务器创建带时间戳的逐文件备份并记录所有者/权限。仅上传批准文件，执行 PHP 语法、哈希、加载、关键 hook 及既有中英文只读关系校验。实际测试性保存、模型调用、缓存清除均需要相应独立授权。

历史标签清理是另一项数据变更。先做只读精确名称及完整关联审计、固定候选清单，预览保存方向与全部 URL。创建可恢复的 RDS 完整数据库备份并验证时间点恢复，另保存相关翻译组、文章关系和已有 Nginx 跳转配置。授权必须明确允许对应范围的标签/关系删除及必要 URL 缓存清理。按固定小批次执行并校验，保留已完成/未完成日志。中断时优先按计划 ID 恢复；外部变更、损坏的现场关系或无法确定基准时停下审查，并根据备份及日志恢复。代码回滚与数据回滚分别确认，恢复数据前检查是否已有其他正常新增文章和标签，以免误覆盖。

## 6. P0 冻结 checkpoint（2026-12-20）

本次冻结仅包含已验收 P0 代码、测试和记录。三个仓库的既有不相关未跟踪文件保留在工作区。跨仓库配套本地提交：

- `tag-merge`: `f02ae809a67fbefeb74d348180afb28333f0e3af`（维护入口退役与完成日志的跳转规则导出）。
- `wordpress-polylang-w3tc-cache-compat`: `713ce121400eed881e604833265041056e84d2dc`（共享事件的缓存兼容）。
- 本仓库包含此记录的 P0 checkpoint 为两者的业务逻辑来源。正常标签维护需要本仓库的 MU Plugin；实际运行 W3TC 多域名站点需要配套缓存兼容版本。Git 提交只在本地建立，生产未部署。

冻结时重新核对上述候选文件的 SHA-256、102 项集成结果和三个仓库的 diff 空白检查；移除共享文件中一行空白字符，业务代码未修改。
