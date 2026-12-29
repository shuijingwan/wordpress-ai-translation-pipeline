# WordPress 隐私管理维护

2026-12-27 已完成生产部署和验收。2026-12-29 只读复核了四项正文的 SHA-256 和两项页头优先级。维护工具保留 2026-12-21 的安装快照作为变更前基线。此前的安装、关联翻译、菜单追加及旧回退流程已退役。

## 维护范围

- WPCode 17917（HTML、全站页头、原优先级 10、现为 9）使用 analytics-consent.html。现有 GA4 衡量 ID 和百度站点 ID 保留。原 17860 为 draft，18205 AdSense、17941 CTA、19367 公共 PHP 均只核验。script-exclusion.php 是既有排除逻辑的参考源码，已包含于 19367。
- policies/zh.html、en.html、ja.html 分别更新现有 8034、20110、28423 正文。保留 Polylang 翻译组、菜单 17749、17750、28426、公开 URL 及 SEO。Google 消息继续使用 https://en.shuijingwanwq.com/privacy-policy/ 。Go 链接指向 https://go-dev.shuijingwanwq.com/translation/#privacy 。
- production-manifest.json 中的 `sha256` 和 `priority` 记录变更前基线，四项 `candidate_sha256` 和控制器的 `candidate_priority` 对应本次验收通过的生产值。tools/site-privacy-config.php 使用 WordPress wp_update_post、限定 17917 的 update_post_meta 和 WPCode 原生缓存重建，要求独立保存的备份 SHA-256。旧清单或旧备份、未确认漂移与部分应用均禁止继续写入。

## 运行策略及部署限制

参考 Go 提交 bd2762a9f10506c26078d3f032b9098be1d38aa9。GA4 高级同意模式先设置 EEA、英国、瑞士的四项默认拒绝，然后加载 Google tag 与配置。CMP 负责实际更新。百度统计默认启用，同源 swq.baiduAnalyticsRefused 中 1 为拒绝，0 为明确恢复默认。已加载的适用 CMP 提供唯一有效 PublisherTC，核对段结构及用途 1、8 的布尔值与编码位，任一被拒绝即停采。恢复前先结束停采期间的时长。仅由用户可信点击或键盘激活页脚链接并成功调用 Google 撤回接口后恢复默认。合成事件、接口异常或不可用时，保留原选择和本语言政策链接。历史拒绝缺少本地记录且 CMP 迟到时，首次采集可能先发生。

政策页由原服务端过滤器根据 WordPress 隐私页和 Polylang 组排除广告、GA4、百度及 CMP；embed 维持轻量路径。普通页按已有 AdSense 消息处理，本站计数独立。

WPCode 按优先级升序输出，17917 为 9，18205 保持 10。备份及回滚核验原始顺序和优先级 10，应用及验证核验优先级 9 与缓存一致性。仅在指定备份下允许恢复已知的代码或优先级单独变更状态。百度统计默认启用，可能在访客作出选择前采集。此前评审提出的事先授权风险仍需关注。

## 隔离验证

- node tests/p8-privacy-consent-test.js
- tests/p8-privacy-fixture.php 使用克隆的已安装 P8 环境，通过 WP-CLI 注入受控失败与配置漂移。tests/p8-privacy-history-guard.php 只读 capture/verify，比较已存在的历史任务、原生 Job、Cron、自动任务及 IndexNow。
- node tests/p8-privacy-browser.mjs <本轮网页快照目录> <P8供应商静态文件目录>，附加 --long-withdrawal 检验恢复后时长。Chrome 使用本地静态脚本、合成 CMP 回调及请求拦截，按文档加载标识核对主 GA4 page_view，使用 CDP 输入验证鼠标、触屏和键盘操作。来源、命令、哈希和验收结果见本轮私有检查点。
