# AGC Browser 功能与问题修复对照表

本文件记录产品功能、遇到的问题、原因、修复和真实验收结果。用于人类开发者与 AI 快速查阅，不替代 [ROADMAP](../ROADMAP.md) 的未来任务与验收门槛，也不替代 [architecture](architecture.md) 的详细技术决策。可复用 Chromium 内核的记录在 [MyPHP development log](https://github.com/owner888/myphp/blob/main/docs/development-log.md)。

- **已验证**：仅指所述范围实际通过，不能用编译或无头测试代替 GUI 实测。
- **部分验证**：已有部分证据，明确列出仍待验证的范围。
- **待验证**：尚无对应的通过证据。失败与多次修复过程须保留，不删除旧结论来假装一次成功。

每次新增功能、发现问题、修复或回归验收后，同任务更新本表；记录平台、验证命令或实际日志摘要、提交和限制，复杂原因链接架构或路线图。不得提交真实浏览数据、账号凭据、个人设备路径和身份信息。

## M0 / M1 — macOS Chromium 开发预览

| ID / 功能 | 遇到的问题 / 需求 | 原因 | 修复 / 实现 | 验收状态 / 证据 |
|---|---|---|---|---|
| AGC-01 原生浏览器 UI | 需要真正的 Chromium 网页与 PHP 原生 GPU UI 共存 | 系统 WebView 不是桌面产品所选内核 | MyPHP 可选 CEF 后端，产品使用 NavigationSplitView、ListView、WebView 与原生 toolbar | **已验证（开发预览）：** M1.9 真实 Google 网页及原生侧栏截图；`chromium:true` macOS arm64 静态包运行。非生产发行。 |
| AGC-02 独立标签和导航 | 标签需独立生命周期、标题及历史 | 单页原型不适用多标签 | `BrowserTabs` 稳定 ID、每标签独立 WebView、切换隐藏而非销毁，真实 CEF 事件更新状态 | **已验证（核心范围）：** 多页独立导航、关闭一页后另一页继续，实际多标签退出归零；完整快捷键与长时间使用待回归。 |
| AGC-03 侧栏与输入焦点 | 选中行过强，地址栏焦点有时无法从网页取回 | 默认 accent 选择与浏览器侧栏不一致；Native/WebView 焦点交接不足 | 原生 neutral selection、侧栏显隐与菜单快捷键；MyPHP FocusState 显式请求焦点交还 | **部分验证：** `9b529df` 产品修改、截图确认双标签和选中样式，无头焦点测试通过；完整菜单/剪贴板/输入法/键盘遍历待验收。 |
| AGC-04 重复启动 / 重建 | 已运行时再次执行被当作失败；替换运行中 bundle 有风险 | CEF singleton 正常转交退出未区分 | MyPHP `6c9bfd58` 识别 NORMAL_EXIT_PROCESS_NOTIFIED，拒绝覆盖运行中 bundle；文档提示先 Cmd+Q | **部分验证：** 编译、检查通过，重复启动全流程仍待专项回归。 |
| AGC-05 多标签退出 | Cmd+Q 时 `Chromium page close timed out`，随后 FFI 崩溃 | AppKit 关闭回调里同步等待 CEF close，阻塞其后续事件循环 | MyPHP `bd338b26` 异步关闭确认，延迟窗口/应用销毁；`12cc975` 原生 New Tab 空白状态 | **已验证：** 实际多标签退出，无 FFI 崩溃，`handles 0, live handlers 0/0`。 |
| AGC-06 加载控制与页面缩放 | 偶尔放大/缩小不生效 | 自定义菜单漏掉 Cmd+=，重复计算并设置因子而非原生步进 | `c959f81` 原生 zoom role，MyPHP `0181c621` CEF zoomIn/zoomOut/reset；实际缩放日志 | **已验证（缩放）：** 连续 100→110→125→110→100 及 66.7–100% 步进正常；忽略缓存刷新专项待测。 |
| AGC-07 Stop 保留网页 | 点击停止后网页消失，有时触发重新加载 | Stop/Reload 点击后重新读取 loading，可能变成 Reload；已提交页面与加载状态耦合 | `c959f81` 捕获按钮操作与标签 ID，Stop 只取消加载，保留已提交 URL 和 WebView | **已验证（实际 UI）：** 慢速 fixture 显示部分内容后 Stop 保留绿色区块，URL 不变；独立 `smoke-stop` 待跑。 |
| AGC-08 渐进式加载 | 等待很久、整页一次性显示，而不是逐步呈现 | 新标签的 WebView 依赖已提交 URL；首导航前仍是 about:blank，原生视图隐藏 | `bebcb53` `showWeb` 展示状态与 commit/loading 分离，导航请求时挂载；MyPHP `3ed5adf5` surface 日志及流式 fixture | **已验证（实际 UI）：** `smoke-progressive` 通过；实际 AGC 绿色先显示、约 5 秒后蓝色出现；surface 在请求约 27ms 后、commit 前显示，Stop 保留内容。 |
| AGC-09 冷启动前台 | 启动时窗口在后面，必须点 Dock | 经终端直接执行 Mach-O，macOS 未接受自激活；首帧后激活仍 `active=no, key=no` | `f9537ce` 首帧后 show（首次方案未通过）；MyPHP `8f0f1305` 使用 LaunchServices `open -W -n`、跟随日志、正常退出 | **部分验证/重新开放：** 此前无需 Dock、key/active、退出归零；后续 LaunchServices 仍首帧 inactive，见 AGC-14；Ctrl+C 专项待测。 |
| AGC-10 Profile 与生产权限 | 开发包钥匙串反复提示，拒绝后密码存储加密不可用 | ad-hoc 测试签名、尚未建立生产身份与持久加密验证 | 独立 app-specific keychain，真实 OS 授权，不禁用沙箱或加密；计划稳定签名与 Profile 持久化 | **待验证（生产）：** `userCanceledErr` / `Encryption is not available` 已记录。不能据此声称密码存储或生产安全通过；预览不要输入真实敏感数据。 |
| AGC-11 地址栏搜索（M1.14） | 只能输入网址，普通词/中文无法搜索，带端口裸域名误判 scheme | 严格 URL 用于所有地址栏输入；PHP C locale 下 parse_url 可能破坏 Unicode host | 独立 resolve 分类：裸 host/IP/端口直达；Google 单编码参数搜索；非法 scheme/凭据本地拒绝；原始 authority 分类 | **已验证（搜索/直达）：** 53 无头检查含 Unicode 失败回归，打包/验签，真实 GitHub、中文及英文 Google 结果截图。 |
| AGC-12 地址同步（M1.14） | SPA/fragment 地址不更新，迟到 blank/网页事件可能覆盖正在编辑的地址 | CEF Address 未映射、pending 与当前 URL 混用 | MyPHP `addressChanged` 区分 commit；每标签 pending URL，忽略焦点内覆盖，取消恢复地址；redirect/SPA fixture | **部分验证：** 53 产品、828 框架检查及 fixture HTTP 通过，最终 HTTPS 地址截图确认；实际 `smoke-api`/本地 redirect/SPA/焦点待测。 |
| AGC-13 用户主动链接新标签（M1.15） | target-blank/Cmd-click 被原生拒绝，无法打开新标签 | CEF popup 策略未通知产品 | 订阅 `newTabRequested`，只处理仍活动/存活 source 的 URL-only 请求；前台选中/后台保留草稿；native popup 始终取消，无 opener/POST replay | **部分验证：** 58 产品、682 框架检查，编译/签名通过；开发者确认 `_blank` 可打开；后台/拦截、历史与退出回归待测。 |
| AGC-14 前台启动复发/延迟空白标签 | LaunchServices 已 active，首帧又 inactive，钥匙串拒绝后仍需 Dock | 启动逻辑未变；原生空白页提前创建隐藏 CEF，可能与授权竞争（非唯一根因已证实） | 参考 Nook 正常窗口生命周期独立实现；空白纯 PHP、正常首窗、首次真实 URL 在同 ID 创建 CEF；空白可直接关闭，不强制抢焦点 | **部分验证：** 64 产品检查/签名构建；开发者确认前台恢复，重复冷启动、首次导航及 blank/real close 仍独立回归。 |
| AGC-15 新标签标题过渡 | `_blank` 新标签先显示 New Tab，再 URL，再 title | 逻辑空白初始化与 CEF 合成 blank title 先于真实网页；URL 已知无需 New Tab | 参考 Nook URL-open 的 host/URL 占位，按 Arc 需求先完整 URL；native 前记录 pending/fallback，redirect 更新 fallback，真实 title 替换，迟到 blank 不覆盖，取消/失败保留原状态 | **已验证（交互）：** 73 产品检查、签名构建，开发者确认真实标题过渡正常。 |
| AGC-16 禁用前进/后退 | 无历史时鼠标经过仍出现高亮 | MyPHP icon-only Button 漏 disabled hover 判断 | 框架统一禁用 hover/press/action，禁用 tooltip 原有 guard；产品保持标准 `.disabled` | **部分验证：** 417 框架检查、benchmark；实际 hover 待测。 |
| AGC-17 网页内查找（M1.16） | 需 Cmd+F 实时高亮、匹配计数/上下一项，切页/关闭不能残留 | Chromium 无 PHP bridge，异步查找可能与编辑/切页竞争 | 参考 Nook 查找生命周期，原生 CEF async Find；FindState query/case/tab generation，清旧页/重查，固定计数、Case/快捷键，pending/无匹配禁用 | **部分验证：** 82 产品/747 框架检查、编译/验签通过；真实高亮/序号推进已观察，自动滚动缺陷见 AGC-18；其他待测。 |
| AGC-18 查找下一项不滚动 | Enter 序号 4/37、高亮正常，页面不滚动 | CEF M158 上游 [#4372](https://github.com/chromiumembedded/cef/issues/4372)，新 scroll_to_match 参数被旧 false 禁用 | 正确修复须 CEF 六参数；新增真实 viewport smoke-find-scroll，保留原生 API 不注入 JS/模拟滚轮/降级 | **阻塞：** 上游 Open/M160，源码/截图确认，测试包构建通过；待修复 SDK 或批准源码编译后实测。 |
| AGC-19 原生网页右键（M1.17） | 需区分页/链接/图片/选区/编辑菜单，禁用不可用操作 | CEF 默认可能含未验收操作，Nook WebKit payload 不适用 | MyPHP CEF 原生受限 model/edit flags；URL 显式复制、后台新标签复用既有监听/源页 guard，无 JS/PHP tracking callback | **部分验证：** 556 框架/82 产品、编译/签名/fixture HTTP；开发者确认实际菜单正常，详细清理待测。 |
| AGC-20 下载管理（M1.18 首版） | 需用户确认保存、进度、暂停/继续/取消，不能后台无提示写文件 | 之前 CEF 下载全拒，异步 callback 与 Tab 生命周期需保护 | 参考 Nook DownloadManager；willDownload opt-in/URL 批准、系统 Save As、DownloadStore 原生字节/终态、quarantine 检查，侧栏下载 sheet/快捷键，活动源页/退出保护，无自动执行 | **部分验证：** 803 框架/95 产品、编译/签名、慢速文本 fixture；开发者反馈成功且真实 7/8 MiB 进度；终态/控制/quarantine/退出仍待，闭页继续与历史待实现。 |
| AGC-21 网站图标（M1.19） | 标签全 globe；初次 HStack 图标行使选中回归 | 缺 CEF favicon API，HStack 不走原生 tagged sidebar 路径 | 参考 Nook live/cache/globe，原生 cookie-free PNG、origin session LRU、异步 token；扩展 MyPHP bitmap Label 保留原生选中 | **部分验证：** 703 框架/105 产品、bench/编译/签名/PNG fixture；首次导航闪退（AGC-22），复测待完成。 |
| AGC-22 Favicon 首次导航闪退 | web commit/address 后突然退出 | MyPHP ObjC++ block 捕获 shared_ptr&，临时 CEF handler 可能释放，独立复现 SIGSEGV | queueFavicon 按值持有，smoke-only 真实 host ownership probe，PNG/解码日志 | **部分验证：** 独立按值正常、真实 host probe、704/105 检查、验签；无用户 crash 栈，实际导航/图标/退出复测待完成。 |
| AGC-23 崩溃报告基础 | 闪退后手工日志缺栈 | PHP 无法捕获 SIGSEGV，raw .ips 有隐私 | MyPHP CrashReporter debug 本地 opt-in、锁 marker、脱敏/下一次 .ips、私有 AGC Server 幂等入口；默认不上报 | **部分验证：** 397 框架/105 产品、真实 PHP 子进程、server SQLite 4/39、签名；真实 native/线上 HTTPS/授权待验收。 |
| AGC-24 主动分享崩溃链接 | 需复用 AGC Server 公开上报/分享链接，无需私有 token | 自动后台统计与公开分享需不同授权，私有 ACK 后本地已删 | MyPHP 独立 shareEndpoint/保留最近，Help > Share Crash Report 明确确认，严格公开 link-only 幂等副本，复制链接 | **部分验证：** 406 框架/105 产品、server 4/52/signature；真实 HTTPS/对话框/链接待测，不自动上传。 |
| AGC-25 Favicon 复验 | AGC-21/22 实测门槛 | 前述 queue 所有权 | 无需额外改动 | **macOS 已验证：** 开发者 macOS 实测：不再闪退，侧栏真图标、切换更新、多标签开关与退出均正常。真实测试钥匙串 `smoke-favicon` 通过 queued ownership、两份不同文档 PNG、退出 handler 0/0 及 GUI smoke。钥匙串授权取消（-128），加密仍未验证；globe fallback 未单独复测。 |
| AGC-26 新标签粘贴 | Cmd+T 后 Cmd+V 需点输入框 | 复用地址节点已为 true 时无新焦点请求（无头复现），原生第一响应者交接不完整 | 地址栏按 tab ID 定键，MyPHP 确保显式原生请求成为第一响应者 | **macOS 已验证：** 588/109 检查、分析、验签；开发者确认 Cmd+T/Cmd+V 实测成功（`7ecfca3f` / `67005e2`）。 |
| AGC-27 默认 Profile 持久化（M1.20.1） | 网站数据重启丢失 | CEF 仅 root_cache_path，默认非持久上下文 | UserData 原生持久化及 session Cookie，三进程 smoke | **macOS 合成数据已验证：** 466/109、签名；后台 111/001/000 加密不可用，开发者真实钥匙串复测 `9d07d25c` 111/111/000，handlers 全 0/0、smoke 通过；静态加密和长期授权待验收。 |
| AGC-28 当前站点数据清理（M1.20.2） | 需要站点登出及存储清理 | CEF context 无通用站点存储清理 | 固定 Storage.clearDataForOrigin、确认 origin 和原生 Privacy 菜单/默认取消 | **macOS 合成数据已验证：** 真实双 origin 111111→000000/111111、handlers 0/0、485/109 检查/签名；开发者确认 GUI 取消 111111、清理后 000000（`017fa820`/`288240c`），加密重启待验收。 |
| AGC-29 默认全 Profile 重置（M1.20.3） | 需要全数据清理 | CEF 无完整 store 清理接口 | 确认正常 quit/shutdown 后独占锁、retire/delete、状态与隔离测试模式 | **macOS 合成数据正常重置已验证：** 真实 reset 111111→重启 000000、root 删除/sibling 保留、handlers 0/0、498/109 签名；开发者截图确认成功提示/000000（`9c72c38f`/`5bcba92`），取消 UI/重复启动另验。 |
| AGC-30 命名持久 Profile（M1.20.4a） | 独立登录上下文；初次同步创建 browser 失败 | CEF context 异步初始化 | 稳定 ID/原生 readiness/隔离，Data profile metadata，Profiles 菜单及 tab/source/favicon scope | **macOS 合成数据已验证：** 三 context/A 共享清理/全重置 0/0，后台 Cookie 恢复失败，870/122 签名；开发者 Default/Work 新建/切换/Cmd+T/正常钥匙串重启通过（`6ed92718`/`5f2bcfb`），重命名交互/自动桌面重启另验。 |
| AGC-31 单命名 Profile 重置/删除（M1.20.4b） | 指定数据与身份生命周期 | context 持有至 shutdown | 精确 child/结果 token/磁盘核验/Data 保存再 ack、命名子菜单 | **自动化生命周期已验证：** native 与实际签名产品独立三进程 non-Cookie 0/0，689/126、签名，全量回归；桌面 dialog/加密 Cookie 另验。 |
| AGC-32 隐私浏览（M1.20.5） | 临时独立窗口/数据/菜单 | 普通持久 context 不可复用 | 空 cache_path 原生验证/owner close 后 page ack，BrowserApplication 独立 state/menu owner、清缓存 | **自动化生命周期已验证：** native/签名产品独立窗口/菜单/重启 0/0，720/130 签名；物理 GUI/快捷键与隐私审计另验。 |
| AGC-33 网站权限（M1.20.6a） | 明确站点授权，iframe origin 误归属 | CEF generic prompt 无 frame | 原生 opt-in/allowlist/TCC、token/取消、Site Permissions 菜单与 context reset | **自动化已验证：** native 两进程通知/位置拒绝/持久/隔离/取消，签名产品后台/重启/重置，799/131；开发者确认真实摄像头、麦克风均 granted/tracks stopped（`f545d546`/`9ac75a6`，麦克风截图）；详细 dialog/TCC/位置允许/通知送达另验。 |
| AGC-34 HTTP Auth/证书（M1.21a） | 站点登录/严格 TLS，初次 Chrome prompt close crash | CEF 默认 routing/IO 回调 | 官方 routing、epoch/主队列、native secure login、证书拒绝无例外 | **自动化已验证：** Basic/Digest/retry/cache/隔离/迟答、TLS -202/正常 HTTPS、签名产品后台 cancel；实际 dialog/client cert 独立门槛。 |
| AGC-35 文件上传（M1.21b） | 网页 file input | CEF chooser 原先拒绝 | opt-in secure main-only、选择普通文件、system panel、token/校验、smoke-only click | **自动化已验证：** 真实 multipart 单/多 bytes、取消/非法/folder/迟答/关闭 0/0，804/131 签名，production 无测试 symbol；实际 picker 点击待验收。 |
| AGC-36 Spaces/Nook shell（M2.1） | 1:1 参考布局/space & Profile | detail toolbar 固定、tab 全局 | 框架 sidebar toolbar/inset/visibility/contextMenu，Data spaces/菜单/懒导航 owner | **自动化已验证：** 签名双进程 spaces/回归、762/144/bench；本机截图/control 不可用，视觉对照待验收。 |
| AGC-37 Nook 截图复修 | 顶部 » / 完整 URL / dock 差异 | 重复 reserve、仅 tail truncation | 紧凑 toolbar、head/middle、compact 地址/hover、选中底色 | **自动化已验证：** 723/148/bench、签名 Spaces/private；修后真实截图待对照。 |
| AGC-38 收藏/固定与空态（M2.2a） | 新截图导航正常、空态 phantom/center；缺真实 saved | 旧 blank tab 语义、无 durable identity | draft URL 才建页、空态、Data saved URL/icon/native scroll/grid/pin | **自动化已验证：** 签名双进程 saved/全产品回归、766/157/bench；实窗 grid/folder/drag 待验收。 |
| AGC-39 地址面板与四列收藏 | 开发者双图拒绝 inline edit | 缺 overlay palette、收藏宽度不一致 | 350pt panel/本地标签切换/236pt 四列/IME | **自动化与原生测试图通过：** 172 checks、真实签名 saved 双进程、合成 native GPU frame；实窗/主题后续。 |
| AGC-40 搜索面板字体/图标 | 2× 实图 prompt 粗、magnifier 高 | 显式 symbol ×1.2/方框、输入字重丢失 | 框架 exact glyph/weight，按实图 header/rows/真实 info | **原生图与自动化通过：** 567/174、签名 saved、bench；前台/版本/主题待验。 |
| AGC-41 Nook v1.7 基准 | 开发者明确实图为 Arc，先 Nook 源码 | shared panel 混合设计 | global centered/URL anchored、源码字号尺寸/预填 selection/sidebar260 | **原生测试图与自动化：** 442/180、签名 saved 菜单&CEF、bench；前台/其它功能另验。 |
| AGC-42 Space theme/宽度 | 固定宽/neutral 与 Nook 不同 | 缺 theme Data/drag/custom chrome | 真实 puck/渐变/强度、width clamp/snap/hide/reset、通用 background/cursor | **自动化/原生图：** 785/203、签名 Spaces/saved 双进程、bench；mode/noise/preset/haptic/foreground 待验。 |
| AGC-43 主题预设/纹理 | 只有单页、无dial | 缺 tone/periodic bitmap/Data | 27预设/灰阶/4cache tile/真实dial/通用Image tile | **自动化/原生图：** 812/218、签名 Spaces 双进程/bench；mode/wheel/haptic 待验。 |
| AGC-44 hover close/loaded saved | 缺 trailing action、weighted title越界 | native row缺action/稳定ID/rich ellipsis | 36pt row/20pt action、真实reset/unload/remove、框架ellipsis | **自动化/原生图：** 813/230、签名 saved/Spaces、bench；physical hover/剩余交互另验。 |
| AGC-45 嵌套文件夹与拖拽排序（M2.3） | 缺少持久化嵌套文件夹与拖拽排序 | 保存项为扁平结构，标签行缺缩进/拖拽，Button 提升拖拽丢起点 | 5层嵌套文件夹/环路保护/字母排序/子树删除、拖拽重排与移入、框架起点修复 | **自动化/原生图：** 845/248、签名 saved/Spaces 双进程 0/0、2× 原生图/bench；行内重命名/跨区拖拽另验。 |
| AGC-46 标签会话懒恢复与快捷键（M2.4） | 重启丢失普通标签、缺重新打开与空间快捷键 | 无会话表与已关闭栈 | BrowserSessionRecord 懒恢复、50条已关闭栈（Cmd+Shift+T）、Space/侧栏/复制快捷键 | **自动化/真实 CEF：** 267 检查、签名 spaces/saved/private 双进程 0/0；滑动/自动隐藏/历史后续。 |
| AGC-47 本地浏览历史与命令面板匹配（M2.5） | 缺按 Profile 隔离的本地历史、历史面板与命令面板匹配 | 无历史表与本地检索 | BrowserHistoryRecord（2000/Profile）、Cmd+Y 搜索/单删/清空、命令面板匹配 | **自动化/真实 CEF：** 276 检查、签名 spaces/named 0/0；远程建议/设置中心后续。 |
| AGC-48 设置中心与持久化下载历史（M2.6） | 搜索引擎写死 Google、下载仅会话态 | 缺设置弹窗、偏好字段与下载历史表 | 5 种搜索引擎与启动恢复开关、Cmd+, 设置弹窗、200 条下载历史（隐私隔离） | **自动化/真实 CEF：** 286 检查、34 文件静态分析、签名 spaces 0/0；M3 优化后续。 |
| AGC-49 后台标签休眠与卸载（M3.1） | 后台空闲标签持续占用 CEF 渲染进程 | 缺标签卸载与空闲休眠策略 | unloadTab/unloadInactiveTabs/hibernateIdleTabs（保护当前页与活动下载）、60s 巡检与设置项 | **自动化/真实 CEF：** 290 检查、签名 spaces 0/0（实测释放后台 CEF 视图并懒重开）；包体优化后续。 |
| AGC-50 Chromium 语言包裁剪（M3.2） | 打包包含 220 个 .lproj（51 MB） | 缺按需裁剪配置 | myphp.json chromiumLocales 仅保留 en/en_GB/zh_CN/zh_TW | **实测验证：** 367.4 MB → 319.4 MB（-48 MB）、深层签名与真实 CEF spaces 双进程 0/0 通过。 |
| AGC-51 原生差分更新与 UpdateCapsule（M3.3） | 缺少应用内更新检查与侧栏更新胶囊 | 未接入 Updater 插件 | Native Ed25519+bsdiff 插件、Help/Settings 检查入口、条件式 UpdateCapsule | **自动化/签名包：** 293 检查、34 文件静态分析、319.5 MB 深层签名通过；正式签名/公证/线上 feed 待发版验收。 |
| AGC-52 行内重命名、跨区拖拽与滑切 Space（M2.7） | 重命名走弹窗、拖拽仅同区、无双指滑切 Space | 侧栏缺行内输入与水平滚轮钩子 | 行内 TextField 重命名/自定义标题、四类跨区拖拽、侧栏水平双指滑切 Space | **自动化/真实 CEF：** 320 框架 + 305 产品检查、bench、签名 spaces/saved 0/0。 |
| AGC-53 首次引导与浏览器数据迁移（M2.8） | 缺首次启动引导页与 Arc/Safari/Dia 数据迁移 | 无引导流程与格式解析器 | 4 步森林绿引导页、BrowserImporter（Arc/Safari/Dia 安全 URL 过滤）、File > Import 入口 | **已验证（Air 实测）：** 316 检查、2× 原生图通过，Air 实机导入 Arc 数据成功。 |
| AGC-54 Nook v1.7.0 侧栏 1:1 拖拽与手感对齐 | 侧栏拖动无跟手卡片/粘手/无震动/缺 Favorites 动画/点击收藏丢图标/文件夹不能放 New Tab 下混排 | 缺真实指针命中、mouseMoved 补发 mouseUp、DragGesture 同帧 invalidate、AnyTransition 注册与普通区混排 | MyPHP `b769ff18` + 产品 `14fd3b3`：指针四区命中、文件夹三分命中、48×48 Favorites 卡片变形、`snappy(0.3)` 弹簧占位、触控板震动、点击保留持久化 Favicon、`SpaceSeparator` 悬停 `↓ Clear`、`TAB_FOLDER` 与普通标签自由混排 | **部分验证：** 352 项无头检查 + 35 文件静态分析全绿，Air 实测拖拽/震动/去蓝框通过；`14fd3b3` 普通区文件夹混排待 Air 实测。 |

## 后续任务

可配置搜索引擎、新标签链接回归、网页内查找回归、Spaces、收藏夹、固定标签、历史、会话恢复、生产权限与 Profile 均按 [ROADMAP](../ROADMAP.md) 推进；尚未实现的功能不应作为已完成条目。每个新问题保留实际证据及验收状态，更新本表而不是只在聊天记录中说明。
