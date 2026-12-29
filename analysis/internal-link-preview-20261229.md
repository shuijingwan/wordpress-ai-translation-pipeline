# 站内文章链接本地化与历史修复

[操作说明](../README.md#站内文章链接与历史修复)列出预览命令、隔离要求和保存入口。本文记录判定依据与回归场景。实际文章、翻译映射、位置清单和恢复备份仅在私有环境保存。

## 如何判断一处引用

[共享判定核心](../swq-internal-links/resolution.php)同时读取源文和译文，结合区块、容器及引用顺序核实每一处链接。文章标题会被翻译，作者也可能使用“上一篇文章”等描述性文字。同一篇文章可以在多个段落引用同一目标，因此标题完全相同和只出现一次都不作为必要条件。

- 对普通引用，核实文章类型、语言组、反向关系、发布日期、域名和永久链接。目标译文须已公开且无密码。仅有路径中的数字不足以确定文章身份。
- 先给已本地化的链接匹配原文位置，再处理剩余引用。每个链接只能匹配一次。参数和片段须完整对应，普通链接无法抵扣这些引用。
- 明确选定语言的文字、`title`、`aria-label`、`keep-original-link`、并列版本、可见网址、代码、媒体和结构化绑定保留原状。讨论一种语言本身不等于选定链接语言。
- 对应位置不确定、索引冲突或目标暂缺时保留原址。原文有链接而译文没有时只报告缺失。目标译文后来发布，可使用新快照重新预览。

## 翻译与保存

[整篇翻译](../swq-ai-translation-pipeline.php)在 `apply_validated_package()` 完成模型输出及原始 URL 校验后才本地化链接。按偏移从后往前替换允许的 href，重新定位后反向还原并逐字节比较。将最终正文交给 SlyTranslate 保存和读回。原始模型响应及付费回执保持不变，发布验收核对最终保存结果。

[更新监听器](../swq-multilingual-relations.php)识别 `SWQ_Internal_Link_Repair::saving( $id )`，跳过维修和恢复。普通中文编辑仅改动 href 也会登记整篇覆盖任务。相同内容再次保存不应新增任务。

## 隔离验证和恢复

[修复工具](../tools/internal-link-repair.php)仅支持标记过的隔离库。首次执行在关系锁和单篇事务内重新核对完整计划，保存前写入并验证原始备份。仅允许已批准的正文变化。单篇失败回滚该篇，先前已提交的文章需按各自备份恢复。

重跑和恢复核对批准摘要、原始备份、当前正文、文章身份及必要成员关系。允许在原翻译组增加其他语言。必要成员被替换、正文被再次编辑或备份损坏时停止，避免覆盖后续工作。

执行前应核实站点修订策略和保存钩子。导入隔离夹具时可能已经添加 `_encloseme` 等临时标记，验证时也要覆盖标记原先不存在的情况。修订记录无法替代独立备份。数据库回滚不会撤销已发出的网络请求。

| 回归入口 | 重点检查 |
| --- | --- |
| [链接判定](../tests/internal-link-resolution.php) | 部分本地化、重复引用、语言意图、特殊链接和逐字节还原 |
| [整篇翻译](../tests/internal-link-pipeline.php) | 首次生成、已有目标、跨语言发布及回执一致性 |
| [维修与恢复](../tests/internal-link-repair.php) | 输入变化、关系扩展、中断恢复和重复执行 |
| [自动覆盖](../tests/automatic-overwrite-integration.php) | 连续编辑、过期任务结算、公开资格与已确认回执复用 |

参考 [Polylang 接口](https://polylang.pro/documentation/support/developers/function-reference/)、[WPML 作者保留机制](https://wpml.org/wpml-hook/wpml_keep_link/)、[WPML 迟到译文](https://wpml.org/documentation/plugins-compatibility/elementor/translate-links-in-elementor-repeater-items/)和 [TYPO3 语言选择](https://docs.typo3.org/m/typo3/reference-typoscript/main/en-us/Functions/Typolink.html)。未引入新生产依赖。
