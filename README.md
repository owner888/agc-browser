# AGC Browser

A planned Chromium-based desktop browser with a native PHP user interface, built on [MyPHP](https://github.com/owner888/myphp). The browser chrome follows a sidebar-first, workspace-oriented design; web content will use Chromium via CEF rather than an HTML application shell.

**Status:** M0 feasibility passed on measured macOS arm64 scope, including real local navigation and live CSS viewport. M1 native multi-page and typed PHP runtime regression passed; ordered page events passed; event-driven PHP dispatch and prompt-free fixture passed; restricted public WebView local preview passed; real HTTPS passed; normal CLI opt-in static packaging/bootstrap built, interactive bundled app regression pending; production API not ready. There is no runnable browser release.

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

AGC Browser 使用 PHP + MyPHP 开发原生浏览器，参考 Arc 的交互和 Nook 的产品架构，但独立实现，不使用 Electron、Node.js、Qt 或 Swift 应用 helper。MyPHP 的 macOS arm64 M0 已实测可行性通过，包括真实导航、实时 CSS viewport、原生 UI、基础中英文输入及生命周期；M1 多页面与 PHP 封装实测通过，有序页面事件实测通过，事件驱动 PHP dispatch 及免提示 fixture 通过，受限公开 WebView 本地预览实测通过，真实 HTTPS 通过，正常 CLI 显式静态打包/初始化待交互回归，生产 API 尚未就绪，生产沙箱与凭据仍待验证，尚无浏览器产品发行版。

- [产品路线图](ROADMAP.md)
- [开发规范](AGENTS.md)
- [技术架构与决策记录](docs/architecture.md)
- [MyPHP 标准开发流程](https://github.com/owner888/myphp/blob/main/docs/project-workflow.md)
- [MyPHP](https://github.com/owner888/myphp)

The project's own code is licensed under [MIT](LICENSE). Third-party components will retain their respective licenses and notices. AGC Browser is independent of Arc and Nook.
