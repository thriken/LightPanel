# 第三方依赖

## Tiny File Manager 2.6

- 上游项目：https://github.com/prasathmani/tinyfilemanager
- 文件：`tinyfilemanager.php`（单文件，MIT License，CCP Programmers）
- 来源：`https://raw.githubusercontent.com/prasathmani/tinyfilemanager/master/tinyfilemanager.php`
- SHA256：`ebe21835602c1f892cfdf1ab37aa64edd37a1c79203dce90b1d7ccf64c0f7017`

安全集成方式：由 `panel/public/tools/filemanager.php` 以 `FM_EMBED` 模式引入，禁用其内置账号（`$use_auth = false`），仅经 LightPanel 的入口头部 `X-LightPanel-Entry` + 登录会话鉴权后访问；根目录限定为 `site_root`，排除 `panel` 目录，且面板 FPM pool 不持有 sudo 特权。

## qrcode-generator（JavaScript）

- 上游项目：https://github.com/kazuhikoarase/qrcode-generator
- 文件：`panel/assets/vendor/qrcode.js`（MIT License，Kazuhiko Arase）
- 来源：`https://raw.githubusercontent.com/kazuhikoarase/qrcode-generator/master/js/dist/qrcode.js`
- SHA256：`79ec86f82856005b1c887905cfccfcfbec3821ca61c7fd5a952faa5f778f791c`
- 用途：在「账户安全」页离线渲染 TOTP 的 `otpauth://` 二维码，不依赖外部 CDN。
