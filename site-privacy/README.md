# WordPress 隐私管理维护

本目录是博客共享隐私配置的本地正式候选来源。运行时仍由现有 WordPress、WPCode、Polylang 和区块菜单维护，只有在独立生产授权及当前基线验证通过后才同步配置。不要直接从 Go 项目复制其他运行时文件。

## 来源与目标

- `analytics-consent.html` 对应 WPCode 17917（HTML，site-wide header，priority 10）。保留正式 GA4 和百度统计标识。17941 CTA 和 18205 AdSense 保持现行业务配置，17860 的旧百度装载片段在发布共享 controller 后停用，保留其原始代码及配置供可验证恢复。
- `script-exclusion.php` 由配置操作器追加到现有公共 WPCode 19367，片段 ID 从 manifest 获取，原有模板、首页链接和系列显示代码完整保留。通过 WPCode 原生输出过滤器，在服务器渲染时排除 17917、17860、18205 的输出。政策页依据 WordPress 的 `wp_page_for_privacy_policy` 配置及 Polylang 翻译关系识别，新语言建立正常政策翻译关联即继承规则。
- `policies/zh.html`、`policies/en.html`、`policies/ja.html` 分别对应现有政策页 8034、20110、28423。中文为语义基准，保留 ID、标题、公开 URL 与原有语言身份。三语组通过 Polylang 正式 API 补齐英文成员。页脚导航使用现有 17749、17750、28426，统一政策链接和 `#privacy-choices` 入口。
- `production-manifest.json` 约束已审计的原始对象、源码 SHA、菜单、语言和路径，供正式部署前漂移检查。`tools/site-privacy-config.php` 使用 WPCode、WordPress 和 Polylang 原生保存与恢复机制。正式部署时将本目录和该工具放入已批准的服务器私有暂存目录，工具在 WordPress CLI 的管理员上下文运行。它的 `backup`、`apply`、`restore` 模式各要求明确的操作目标和私有备份文件。备份和应用之间核对实际对象及候选身份；恢复时验证候选或原始内容，保护范围外的对象。缓存失效由正式部署步骤另行控制。

## 正式策略

基于 Go 项目 `scripts/analytics-consent.html` SHA-256 `083ed6b68c568cc3b2b6c7126ad6398b4aed3b5c78c3214de063a6ae92d74900` 及 2026-12-20 正式隔离验证。GA4 Basic Consent Mode 在完成适用的真实选择之前阻止统计 tag。对真实非适用且无冲突信号的访问，采用维护者已批准的地区默认策略。Google CMP 的广告用途由原生 AdSense 处理；百度统计只在有效的 Publisher 1/8 双用途同意时启用。拒绝、撤回或状态异常立即停止相应统计。撤回界面打开时，暂时停止两套统计并防止过时同意回调重新启用。加载的 provider 只初始化一次。页脚选择链接在适用状态下打开现有 CMP，否则转到本语言政策的说明位置。

WordPress 正常页面通过现有 AdSense 原生 CMP 装载。隐私政策页依照 [Google 披露页面要求](https://support.google.com/adsense/answer/10961370) 排除广告、GA4、百度统计及 Funding Choices 加载入口，页脚选择链接跳转至本页说明，由说明中的当前语言首页链接引导访问者到普通页的有效 CMP 入口。无广告且无统计的 WordPress embed 文档维持其原有轻量路径；若实际发现有统计且不加载广告的普通页面，先核实 CMP 覆盖，再复用已验证的独立标记。现有政策页面、语言切换、SEO 及功能性资源保留。

## 验证与发布

- `node tests/p8-privacy-consent-test.js` 运行共享状态和时序测试。
- `tests/p8-privacy-fixture.php` 在明确的 P8 隔离库中以只读审计快照为输入准备真实组件与初始对象，含实际页眉页脚；三语配置应用及恢复演练后，使用 `extend-policy <fixture-evidence-dir>` 添加第四语言政策成员。`tests/p8-privacy-history-guard.php` 验证真实本地历史计划和自动化开启时的状态不受配置影响。
- `tests/p8-privacy-browser.mjs` 接收 P8 本地实际网页快照目录和 P8 只读审计静态 JS 目录，通过完全阻断外网的离线 Chrome 使用真实 provider 静态代码，覆盖三语、第四语言、拒绝、撤回、重复初始化与地区默认；`--long-withdrawal` 进行较长的真实 provider 撤回测试和百度独立授权；`--policy-only` 离线回放实际政策 HTML 和 `tmp/p8-fixture` 的本地静态资源，验证语言下拉菜单、真实对应链接、政策导航和不同已保存同意状态。
- 正式发布前确认三语公开政策全文及共享控制台的当前有效消息、保留设置和隐私选择。以唯一 Git checkpoint 中的候选、SHA-256、实际配置清单和生产备份作为发布依据。本目录中的正文已经包含先前实际核对所得的保留设置，外部账户在发布前若有变化，需要修订三语对应文字并重新确认候选。
