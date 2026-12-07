# AGC Browser

A planned Chromium-based desktop browser with a native PHP user interface, built on [MyPHP](https://github.com/owner888/myphp). The browser chrome follows a sidebar-first, workspace-oriented design; web content will use Chromium via CEF rather than an HTML application shell.

**Status:** M0 in progress. The CEF SDK, native host and local development bundle build are verified in MyPHP; GUI smoke is blocked during macOS startup. There is no runnable browser or downloadable release.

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

AGC Browser 使用 PHP + MyPHP 开发原生浏览器，参考 Arc 的交互和 Nook 的产品架构，但独立实现，不使用 Electron、Node.js、Qt 或 Swift 应用 helper。当前在 MyPHP 中进行 CEF 技术验证，已确认 SDK 与 PHP FFI ABI 并编译宿主及 helper，本地测试包签名通过，但 GUI 启动阻塞，尚无可运行浏览器。

- [产品路线图](ROADMAP.md)
- [开发规范](AGENTS.md)
- [技术架构与决策记录](docs/architecture.md)
- [MyPHP 标准开发流程](https://github.com/owner888/myphp/blob/main/docs/project-workflow.md)
- [MyPHP](https://github.com/owner888/myphp)

The project's own code is licensed under [MIT](LICENSE). Third-party components will retain their respective licenses and notices. AGC Browser is independent of Arc and Nook.
