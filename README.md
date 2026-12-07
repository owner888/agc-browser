# AGC Browser

A planned Chromium-based desktop browser with a native PHP user interface, built on [MyPHP](https://github.com/owner888/myphp). The browser chrome follows a sidebar-first, workspace-oriented design; web content will use Chromium via CEF rather than an HTML application shell.

**Status:** M0 in progress. Interactive Chromium smoke passed repeated lifecycle, side-by-side native UI and basic English/Chinese page input. Native sheet, corrected placement, external pump and idle/helper smoke passed; navigation and live CSS viewport confirmation, production sandbox and credentials remain pending. There is no runnable browser release.

## Architecture

| Layer | Technology |
|---|---|
| Application | PHP 8.4+ / 8.5 |
| Native UI | MyPHP, SwiftUI-style views |
| State | Automatic Observation |
| Persistence | MyPHP Data / SQLite |
| Desktop web engine (planned) | CEF / Chromium |
| Desktop graphics | Metal / Direct3D 11 / OpenGL |

This repository owns the browser product. The reusable Chromium integration, platform hosts, runtime packaging and native integration tests belong to MyPHP. See the [product roadmap](ROADMAP.md) and [framework integration roadmap](https://github.com/owner888/myphp/blob/main/docs/browser-roadmap.md).

macOS Apple Silicon is the first target, followed by Windows and Linux. Mobile companion apps will use their system WebViews if developed. Existing MyPHP applications will not need to bundle Chromium.

## 开发

AGC Browser 使用 PHP + MyPHP 开发原生浏览器，参考 Arc 的交互和 Nook 的产品架构，但独立实现，不使用 Electron、Node.js、Qt 或 Swift 应用 helper。当前在 MyPHP 中进行 CEF 技术验证，交互式 Mac 已通过重复 Chromium 页面生命周期、真实原生 UI 并排显示与基础中英文网页输入；原生浮层、定位、原生消息泵与空闲/helper smoke 通过，导航及实时 CSS viewport 确认待完成，沙箱及生产凭据验证待完成，尚无浏览器产品发行版。

- [产品路线图](ROADMAP.md)
- [开发规范](AGENTS.md)
- [技术架构与决策记录](docs/architecture.md)
- [MyPHP 标准开发流程](https://github.com/owner888/myphp/blob/main/docs/project-workflow.md)
- [MyPHP](https://github.com/owner888/myphp)

The project's own code is licensed under [MIT](LICENSE). Third-party components will retain their respective licenses and notices. AGC Browser is independent of Arc and Nook.
