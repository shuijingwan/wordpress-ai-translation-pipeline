# WordPress AI Translation Pipeline

## 中文简介

本仓库用于记录和维护 WordPress 中文技术文章的英文翻译流程，主要涉及：

- SlyTranslate 定制与调用流程；
- 智谱 GLM 与 OpenAI GPT 翻译质量优化；
- Gutenberg 区块和 HTML 结构保护；
- 代码块、短代码、URL、路径和产品名保护；
- Polylang 中英文文章与媒体关系；
- 英文特色图片媒体附件与 alt 同步；
- 自动化测试、技术排查和生产验证记录。

这是从真实 WordPress 站点实践中形成的站点专用实现，不保证能够直接用于所有 WordPress 环境。使用前应在隔离的测试环境中核对依赖、数据模型、插件配置和 WordPress 生命周期行为。

仓库中的域名、服务器目录、文章 ID、附件 ID 和部署记录可能来自真实生产实践。这些信息本身不是认证凭证。仓库不应包含可用的 API Key、密码或私钥，也不应提交自己的 `wp-config.php`、Cookie、Nonce、数据库导出或其他认证数据。

## 当前主要环境

本项目围绕以下组件工作：

- WordPress 与 Gutenberg；
- Polylang；
- SlyTranslate；
- 智谱 GLM、OpenAI GPT；
- PHP；
- 站点专用 MU Plugin。

具体版本、兼容性和运行环境可能随时间变化，应以实际代码、插件头和仓库中的验证记录为准。

## 仓库结构

- `swq-ai-translation-pipeline.php`：当前正式维护及部署取件来源，正式生产版本 `2026.12.18.2`，支持 GLM-5.3 和 GPT-6.2 Sol High 整篇翻译，使用统一的 `SWQ_AI_Translation_Pipeline` 类。
- `swq-blog-link-sanitizer.php`：独立博客链接清理 MU Plugin，正式生产版本 `2026.12.19.1`，2026-12-19 生产部署及非公开草稿验收通过。
- `polylang-batch-zh-to-en-tags.php`：当前正式标签维护脚本，在 WordPress 加载前统一使用 admin 域名的对象缓存命名空间。2026-12-09 已部署，9778 个历史标签映射审计通过，新增标签端到端验收待完成。
- `sources/`：分析和复现所需的源码快照；其中可能包含安装态第三方插件源码。
- `patch/`：测试、补丁、候选实现和验证工具。
- `archive/`：历史候选或未发布方案，不代表当前生产版本。
- `evidence/`：真实技术排查、源码收集和部署证据。
- `analysis/`：调用链、根因和方案分析。

这些目录并不都是可直接安装的正式产品。部署或复用前应确认权威文件、版本和适用范围。

GLM-5.3 迁移的来源核对、参数依据及离线验证说明见 [本地迁移记录](analysis/glm53-migration-local.md)。`sources/mu-plugins/swq-glm52-translation-tuning.php` 保留为历史 GLM-5.2 快照，不作为 GLM-5.3 部署文件。

GPT-6.2 Sol High 的本地适配、供应商防护、接口兼容性及验收方案见 [OpenAI 本地适配记录](analysis/openai-sol-integration-local.md)。

正式文件的供应商无关命名调整、生产切换和验收记录见 [MU Plugin 命名及部署记录](analysis/ai-translation-pipeline-rename-deployment.md)。

OpenAI 网关上游 IPv6 不可达导致的 HTTP 502 已由维护者修复；阿里云连续 12 次无鉴权模型列表请求均返回预期 HTTP 401。修复后的短文、代表性长文生产验收均已通过，故障根因、修复、实际请求、结构与语义验证及用量记录见 [GPT-6.2 Sol High 生产验收](analysis/openai-sol-production-acceptance-20261218.md)。

## 博客链接自动清理

`swq-blog-link-sanitizer.php` 处理从 ChatGPT 复制富文本到 Gutenberg 后出现的 `utm_source=chatgpt.com`。保存、更新或发布普通博客文章时，WordPress 在写入数据库前清理 `post_content` 中 HTTP(S)、相对地址和协议相对地址的实际超链接。中文和英文文章使用同一个保存入口；适用文章类型为 `post`。历史文章在下次正常保存时才会清理。

实现通过 `wp_insert_post_data` 在保存过滤链末尾处理经过 `wp_unslash()` 的正文，发生变动时使用 `wp_slash()` 交还 WordPress。使用 WordPress 6.9 起提供的 `WP_Block_Processor` 和 HTML Tag Processor 识别区块注释及真实 `a[href]`、`area[href]`。仅替换受影响的属性值片段，保留原 HTML、JSON、查询参数编码、分隔符、顺序、重复参数、联盟参数及 fragment。参数名称和值按 URL 查询解码后进行区分大小写的精确匹配。只有查询字符串的相对链接清除最后一个参数时保留 `?`，以清除当前页面的查询字符串并保持 Gutenberg 链接有效。

Gutenberg 段落、标题、列表、按钮、图片和媒体文本的超链接来自 HTML。文件区块的 `href` 同时决定区块 JSON、下载链接和与该 `href` 匹配的 PDF 预览 `object[data]`，因此定向同步这些表示；文件名链接使用独立的 HTML `textLinkHref`。导航链接、导航子菜单、社交链接使用其 JSON `url` 属性。嵌入、图片资源地址、其他 JSON 元数据、普通文本、代码示例、Plaintext、`pre`/`code` 以及 Code Block Pro、SyntaxHighlighter 等代码区块保留原内容。对代码或数据等非 Web URI scheme 不应用查询清理。所有处理均为单次文章保存内的内存操作，无前端脚本、后台任务、全库扫描或外部请求。

### 翻译流水线兼容性

2026-12-19 只读核对生产 WordPress 7.2、PHP 8.5.12 及实际 `swq-ai-translation-pipeline.php`，翻译文件版本为 `2026.12.18.2`，本地和生产 SHA-256 同为 `16731135fa7bfebd6baee036857579ef07773b3cbc3fe353abba3e064ee84b88`。安装态 SlyTranslate 的 `PolylangAdapter` 通过 `wp_insert_post()`、`wp_update_post()` 保存译文并维护语言、元数据和关联。WordPress 的普通 REST 文章保存回调在 `rest_dispatch_request` 过滤器返回后执行，现有整篇翻译工作流则在该过滤器内运行。

清理插件通过 `doing_filter( 'rest_dispatch_request' )` 保留该类自定义调度覆盖流程的精确正文保存语义。正常保存后的源文已包含清理过的链接，翻译直接继承这些链接。历史源文若未经正常保存即发起翻译，其原始链接仍由现有保护和 `persist_exact_post_content()` 按验证结果逐字保存，避免临时改写译文再由最终数据库写入还原。译文日后经正常编辑保存时也会清理。现有 URL 校验、Gutenberg 签名、SHA-256 验证、模型请求、Polylang 关联和自动翻译循环防护均沿用正式翻译文件的现有逻辑。

### 本地测试及生产验收

```bash
php -l swq-blog-link-sanitizer.php
php swq-blog-link-sanitizer-test.php /path/to/local-wordpress-source
```

测试需要本地 WordPress 6.9+ 源码及对应的 `wp-content/plugins/slytranslate/inc/` 适配器源码，可以使用只读取得的生产源码快照。测试直接加载 WordPress HTML API、区块解析器、hook API 及 SlyTranslate 生产适配器，通过内存数据库和 Polylang API fixture 验证保存行为，并调用正式翻译流水线实际 URL、区块、精确保存方法。测试不启动 WordPress 站点、不连接数据库和模型服务。

2026-12-19 离线验收使用实际生产 WordPress 7.2 源码，新清理及兼容性测试 117 项通过，原有翻译回归套件 752 项通过（其中 GLM-5.3 迁移 70 项、工作流 25 项，GPT-6.2 Sol High 405 项）。另使用生产 Gutenberg JavaScript 构建在本地隔离浏览器内生成区块，清理后通过编辑器原生 `wp.blocks.parse()` 及 `isValid` 检查区块、层级和链接，13 组样本全部通过。测试涵盖正常富文本链接、联盟链接、百分号与 HTML 实体编码、代码保护和文件区块双重表示。

### 生产部署及验收记录

2026-12-19 15:22:16（Asia/Shanghai）获得明确授权后，原子安装唯一新文件 `/data/wwwroot/www.shuijingwanwq.com/wp-content/mu-plugins/swq-blog-link-sanitizer.php`。部署前目标文件不存在，状态记录保存在 `/root/swq-mu-plugin-backups/swq-blog-link-sanitizer.20261219T152216+0800.3104757/deployment-before.json`。安装后的版本为 `2026.12.19.1`，权限 `root:root 0644`，生产 PHP 语法检查及实际 MU 加载验证通过。生产与本地 SHA-256 均为 `069b7e83545d2790292abb730fb595df8fb7d71d7d0fd564ffe71152684144d8`。正式翻译插件 SHA-256 仍为上述生产基线。

使用生产 WordPress 7.2 REST 文章控制器及现有管理员编辑权限创建两篇非公开验收草稿。每篇完成首次保存、含待清理参数的更新、幂等的重复保存，并在每次保存后读取 `content.raw` 与数据库原始正文。随后使用独立启动的 WordPress 进程重新加载、比较 SHA-256。71 项实际保存及兼容性检查、11 项独立重新加载检查全部通过。

| 草稿 | ID | 最终正文 SHA-256 |
| --- | ---: | --- |
| 中文 | 28386 | `8e00b622cb3e2d4d0b1b7104cd6c79a1be5f65456b080a5d59644d8e26ded998` |
| 英文 | 28387 | `57d0cd3521dfc95276c35ad932aee61968024447d8dfdff1f4e00c947684d0b4` |

实际目标链接参数全部移除，联盟参数、编码、顺序、重复项、fragment、代码和 Plaintext 内容与独立预期逐字一致。Polylang 双向关联及语言在保存更新后保持一致，SlyTranslate 实际准备流程取得已清理的精确源文，现有 URL 校验接受正确链接并拒绝联盟参数改动，Gutenberg 结构签名检查通过。将独立 REST 重新加载的实际生产正文交给同一版本的 Gutenberg JavaScript，在隔离浏览器中执行原生区块解析与有效性检查，中英文正文的全部区块均有效，文件区块 JSON、下载链接和预览地址一致。校验所用 `blocks.js` 和 `block-library.js` SHA-256 已与生产再次比对一致。

验收结束时两篇文章均为 draft，保留供维护者审阅。验收包含六次限定的普通文章保存、零模型请求及零出站 HTTP 请求。未修改正式博客、历史文章或其他插件。

## 测试

特色图片媒体附件与 alt 同步相关测试可通过以下命令运行：

```bash
php patch/featured-image-media-sync-tests.php
php patch/featured-image-sync-tests.php
```

`bash patch/run-featured-image-tests.sh` 可检查当前正式文件语法并运行当前特色图片媒体同步测试，同时单独校验历史源码快照语法。

Plaintext 区块完整性、受保护 Token 和相邻 Token 修复测试可通过以下命令运行：

```bash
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
```

测试使用轻量 mock/stub 验证站点专用逻辑，不能替代与目标 WordPress、Polylang 和 SlyTranslate 版本一致的集成测试。
Plaintext 历史测试仍覆盖 `sources/` 快照；GLM-5.3 迁移测试另行覆盖当前维护版本的 Plaintext 请求与还原行为。

## 安全说明

- 不要提交真实 API Key、Access Token、Cookie、Nonce、session、数据库密码、私钥或 `wp-config.php`。
- 真实域名、目录和文章或附件 ID 本身不属于认证凭证；安全不能依赖隐藏公开路径或资源 ID。
- 生产操作前必须自行创建可验证备份，并执行语法、依赖和行为检查。
- 从本仓库复制命令时，应重新确认目标路径、权限和环境，避免将示例直接用于其他站点。

## 许可证

仓库所有者原创且有权授权的代码和文档采用 MIT License，完整条款见 [LICENSE](LICENSE)。

第三方代码、vendor 依赖、翻译和资源继续遵循其各自的原始许可证，并不因收录在本仓库而被重新授权。详情见 [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md)。

## English Summary

This repository documents a production-derived WordPress AI translation workflow. It includes site-specific MU plugin code, tests, patches, source snapshots, and technical investigation records.

Original project code and documentation that the repository owner is entitled to license are provided under the MIT License. Third-party components remain under their respective licenses. Users must review dependencies and test the code in a safe environment before production use. No credentials should be committed to this repository.
