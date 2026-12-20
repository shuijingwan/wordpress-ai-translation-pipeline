# P3 定向修复及验收收尾 2026-12-20

阶段为本地副本修改完成。用户已接受三篇文章标题、摘要和正文的日语语言复核，本轮使用既有真实日语草稿及正式修订值，本轮真实付费 API 调用数为 0，新增费用 USD 0。生产部署、历史数据修改和正式日语域名上线仍需独立授权。

## 基线及源码职责

- 主仓库以 `eebe93a0980de0737e25a83327898c4f943e8b7c` 为父 checkpoint。
- 缓存兼容 `4864c27126db029182c2be740c301954f9231960`、tag-merge `f02ae809a67fbefeb74d348180afb28333f0e3af`、摘要回填 `e2fd42f3c090aafd7adf24d564b924328a39ff0f`、链接清理 `560ae59d4467ffc751d5ac9354cf11977b5a760b` 沿用既有独立职责和 checkpoint。无需修改其他仓库。
- 正式翻译提示词、模型及附件文本仍由 `swq-ai-translation-pipeline.php`（2026.12.20.5，prompt policy v16）维护。正式分类、标签关系和 Yoast 主分类映射仍由 `swq-multilingual-relations.php`（2026.12.20.4）维护。无需改变第三方插件安装文件。

## 实际根因与改造

1. P0 术语 resolver 的 `translate()` 进入主流水线 `translate_auxiliary()`，实际 field prompt 已有自然目标语言和术语简洁要求，但缺少约束通用概念的语义范围。通用 `build_field_prompt()` 明确目标语言只决定表达语言，源概念的语言、地区、文化、产品、受众等限定必须有原文依据。对全部语言和可翻译字段生效。固定模拟服务验证英、日、德术语实际请求含此规则，`输入法配置` 的正式输出保持通用输入法概念。
2. Polylang 3.9.3 的 `create_media_translation()` 复制附件 post 及关联，SlyTranslate 1.11.4 原生 `MediaTranslationService` 处理 caption/description/alt，P1 的统一替换回调同样遗漏 `post_title`。在现有 `translate_new_media_text()` 统一处理附件 title/caption/description/alt。新建时只处理复制的源值；已经不同的目标值及既有附件编辑值继续保留。相同源文本且兼容的单行纯文本字段复用成功译文，包含模型已验证正文中与源图片 alt 精确匹配的译文。富文本描述独立保留格式，人工编辑值不被推定为其他字段的正式译文。一轮同一纯文本失败也不重复请求，保留原有明确媒体警告。沿用 P0 媒体组保护和共享物理文件。
3. SlyTranslate `SeoPluginDetector` 的 Yoast 翻译及清空列表没有 `_yoast_wpseo_primary_category`，而 `PolylangAdapter::create_translation()` 先写通用 meta 再保存 taxonomy，历史流水线未新增目标主分类映射。该字段属于分类关系 ID。P0 adapter 已按父分类递归预解析所有术语，然后原生 adapter 写文章分类及其他关系，P0 核验实际分类集合后用真实 Yoast `WPSEO_Primary_Term` API 读取源有效主分类、P0 Polylang 完整组映射、验证目标实际已关联分类及语言，然后保存并再次读回。有效目标人工主分类保留；无有效源主分类时不猜测。显式 SlyTranslate 数据库配置也不能让主分类 ID 进入普通文本翻译或清空列表；adapter 丢弃任何直接传入的同名普通 meta 值。
4. 实际四语回归发现 Polylang 在 `sync=taxonomies` 时通过 `pll_copy_post_metas` 把 Yoast 主分类新增、更新、删除传播到同组其他语言。P0 已有 managed lock 中对主分类字段排除该复制，正常编辑仍遵守站点原有 Polylang 同步配置。回归使用不同的手动日文主分类、缺失英文主分类和有效中文/德文主分类，验证正式覆盖翻译不传播其他语言主分类。
5. 分类已有正确的递归创建/复用，未建立第二套实现。P3 样本 16915 的目标层级为 100051 → 100054 → 100056 → 100058，仅 100058 实际关联该文章，正符合源文章；另有源多分类样本保持原关联集合。四语测试从四级英文/德文完全缺失及日文仅顶级已存在的状态开始，验证实际父子关系、顶级复用、叶子归属及最后保存的有效 Yoast 主分类。

## 隔离定向修订及数据证据

原 P3 审核包 `tmp/p3-audit/P3-Japanese-review-20261220.zip` SHA-256 `0961ba1c984e7c122f38157992b9e095ad36990499099196d90666d89f30d932` 与用户给定值完全一致。原数据库备份 `tmp/p3-audit/isolated-drafts.sql.gz` SHA-256 `f5b5da37881ab21291208e060890028c4fce34427bbe4f2507cbe188e8992642`。两份原始文件均保留。恢复至专用本地 MySQL `swq_p3_live`、标记为 local 的独立源码副本 `tmp/p3-closeout-site`，预初始化阻断外部 HTTP。完整原始与更新审核材料及 SQL 均留在 Git 忽略的受限目录。

- 37010 → 100117 的正式日语标签修改为 `入力メソッドの設定`。目标语言及实际名称精确查询不存在冲突；在 P0 mutation lock 中使用 WordPress API 原地修订并再次调用 P0 `resolve_term()`，确认正式名称及原 ID、Slug、文章关联和翻译组不变。未触发删除或组整合；P0 正式中文基准整组合并规则仍适用于实际同名冲突。
- 附件 100011、100015、100018 使用用户已正式审核的标题。逐行比对其 caption、description、alt、附件全部元数据、Slug 和 Polylang 组，均保留。物理文件与共用媒体 URL 保留。审核包含完整正式值。
- 16915 → 100013 主分类 36889 → 100058；13834 → 100016 主分类 81 → 100051；9448 无有效源主分类，日语仍无。均通过实际 Yoast API 校验。生产只读样本中的英文 16940、13896 没有该字段，确认早期中译英亦有同一缺失；未修改生产或历史英文数据。
- 三篇日语草稿正文 SHA-256 分别为 `a1ee2933c4f7502177672f6a3e4e65c992313ffe22f03ed773c809e3704ea2b1`、`6143ff02a6738a7551dee9ddc640e5d30e362201f9d60669d34d06aff9006731`、`ba487c4f2cd2ba4b70bea981de08ab73cf6be7376439d6665c5cefb363a4bc27`。九篇中英日文章的 27 个原始标题、摘要和正文 SHA-256 均与原始审核包或原始样本一致。代码、URL、Gutenberg 字节完全保留，原 P3 的 API 请求记录、用量汇总字节也未改变。
- 两篇系列日语草稿的 part 均为空。真实 PublishPress Series 3.2.1 的 counted-status 生命周期在发布时分配 part；独立公开克隆中日语 100016（中文 13834 part 7）和 100013（中文 16915 part 19）分别得到 1、2，P2 `series_order()` 预览、批准执行通过，草稿库未发布。P2 另用受控历史乱序数据实际验证反向发布后顺序修正以及幂等性。无需新补偿机制。

## 实际回归及命令

沿用已下载的真实 WordPress 7.2、Polylang 3.9.3、SlyTranslate 1.11.4、Connector 2.2.1、PublishPress Series 3.2.1、Yoast SEO 29.1、TMS 1.1.0、W3TC 2.11.1 和原有 PHP 扩展 wrapper。P0/P1 使用 `tmp/p3-closeout-p0` 的专用 `swq_p0` 库，P2 使用 `tmp/p3-closeout-p2-parent/p2-site` 的专用 `swq_p2_site` 库。三个数据库均仅在本地新建专用回环容器；真实 P3 发布验证另使用 `swq_p3_public_clone`。新 P1 回归需要在 P0 fixture 中复制并启用实际 Yoast SEO 29.1（P0 单独关系测试仍不需要 Yoast）。

```sh
# 真实 P0/P1 组件初始化完成、Yoast 29.1 启用后
# prepare 写入固定离线 Connector 模型和 SEO 配置
tmp/p0-php tests/p1-pipeline-integration.php tmp/p3-closeout-p0 prepare
tmp/p0-php tests/p1-pipeline-integration.php tmp/p3-closeout-p0
tmp/p0-php tests/multilingual-integration.php tmp/p3-closeout-p0
# P2 实际站点、系列；本地回环 HTTP server 监听 8785
tmp/p0-php tests/p2-site-integration.php tmp/p3-closeout-p2-parent/p2-site
python3 tests/p2-site-http.py tmp/p3-closeout-audit/p2-regression.log --port 8785
python3 tests/p2-cache-http.py "$PWD/tmp/p0-php" tmp/p3-closeout-p2-parent/p2-site --port 8785
# 私有 P3 恢复、定向修订及原验证器；仅专用本地库
tmp/p0-php tmp/p3-closeout-work/revise.php
for id in 9448 16915 13834; do tmp/p0-php tmp/p3-closeout-work/verify.php "$id"; done
tmp/p0-php tmp/p3-closeout-work/publish-clone.php
python3 tmp/p3-closeout-work/preview_http.py
python3 tmp/p3-closeout-work/public_http.py
tmp/p0-php tmp/p3-closeout-work/series-check.php
python3 tmp/p3-closeout-work/assemble.py
```

| 回归 | 实际结果 |
| --- | --- |
| P0 | 102 项，固定术语请求 13 次；四语组、精确标签、整组合并、失败恢复、缓存关联保持 |
| P1 | 134 项，175 次固定模拟生成（Sol 165 次），无外部 HTTP。实际请求 Sol xhigh/128000/600s，无降级，其他模型适配保留。英日德四级分类，Yoast 关系和人工主分类，媒体标题、四相同字段一次请求、正文已翻译 alt 复用、编辑值保护，所有正式入口通过 |
| P2 站点 | 21 项真实数据/系列；235 项实际跨 Host HTTP；15 项 W3TC Disk Enhanced 发布/撤回及缓存失效 |
| P3 | 首次 59 项定向修订断言，重复执行 55 项；原 P3 验证器 60 + 47 + 69 =176 项通过，三篇认证草稿预览、匿名 404 和 sitemap 未暴露，三语公开克隆 67 项 HTTP 通过，系列主分类发布状态另 3 项通过 |
| 离线 | `swq-openai-sol-test.php`、`swq-field-assistant-validation-test.php`、`swq-paragraph-run-test.php`、`swq-plaintext-structure-test.php`、`swq-token-validation-test.php`、`swq-tail-struct-token-repair-test.php`、`swq-adjacent-token-repair-test.php`、`swq-glm53-migration-test.php`、`patch/featured-image-media-sync-tests.php`、`patch/featured-image-sync-tests.php`、链接插件兼容测试（指定实际本地 WP 源码及 sanitizer）通过；所有候选及修改测试 PHP 语法检查、git diff --check 通过 |

新审核包 `tmp/p3-closeout-audit/P3-Japanese-review-revised-20261220.zip` SHA-256 `432dd01b051db3843b7a584fe5f14a0a27d6899c9104d3ded70be1c4154a9b8c`。原 21 个条目完整保留，新增收尾说明及原始字段哈希，总计 23 个条目，ZIP CRC、原始 Gutenberg、原审原译 title/excerpt、费用及请求记录一致性校验通过。更新后的可恢复草稿数据库备份 `tmp/p3-closeout-audit/isolated-drafts-revised.sql.gz` SHA-256 `8b0472b210bb4dd9a0ceab0c3b4ee8518848cc7398ccc5938fdbd40e5bdcb0a5`，已通过 gzip 校验并用于独立发布克隆。测试日志在 `tmp/p3-closeout-audit/`。

## 生产边界

使用 P3 已有不启动 WordPress 的 mysqli READ ONLY 一致性事务导出六篇中英文样本的公开内容及严格限制的关系字段；十二类数据与 P3 原始导出、本轮开始前和本轮结束时一致。生产 15 个文件的 SHA-256 与 P3 原始最终快照完全一致，生产尚无 `swq-multilingual-relations.php`。无生产写入、部署及缓存操作。核验范围限于指定文件和样本字段。原有未跟踪用户调查文件保持原状且排除于 checkpoint。正式生产部署、新语言配置、英文历史主分类缺失的有界修复均等待独立授权。真实已验收文章不再调用 API。
