# ASTERA Agent

Windows çağrı merkezi istemcisi `Agent.exe` olarak paketlenir. Agent firma,
kullanıcı ve parolasıyla giriş yaptıktan sonra bağlı dahiliye ait SIP hesabını
santralden otomatik alır. SIP parolası kullanıcıya gösterilmez; Windows
Credential Manager içinde saklanır.

Uygulama içinde:

- Native PJSIP softphone, gelen/giden çağrı, DTMF, bekletme ve transfer
- Agent kuyrukları ve diğer Agentların canlı durumları
- Mola başlatma/bitirme
- Günlük istatistikler, bekleyen çağrılar ve son çağrı geçmişi
- Firma ve Agent seçimini hatırlayan, şifreyi saklamayan giriş ekranı

Release paketi:

```text
dist\Astera_Agent_20261201\Agent.exe
```

Flutter UI with a native PJSIP/PJSUA2 transport. Windows x64 istemcisi UDP
üzerinden SIP REGISTER ve çağrı işlemlerini yürütür. WebRTC, SIP.js,
WebSocket SIP, Electron veya tarayıcı çalışma zamanı kullanmaz.

## Versions

- Flutter 3.47.5 / Dart 3.13.4
- PJSIP/PJSUA2 2.17, commit `5a457451fa2712ba18e12b01738e8ff3af2b26fd`
- Visual Studio Build Tools 2022, MSVC v143

## Architecture

- `lib/`: shared Flutter configuration, controller, logging, and UI
- `packages/astera_sip/`: platform plugin API and Windows implementation
- `native/pjsip/windows/`: staged x64 headers and static libraries
- `scripts/`: reproducible native build scripts

Flutter sends lifecycle commands over `MethodChannel`. Registration events
return over `EventChannel`. PJSUA2 objects remain entirely in native code.
PJSIP is configured with `mainThreadOnly=true`; Dart pumps
`Endpoint::libHandleEvents()` every 20 ms so callbacks stay on Flutter's
platform thread.

## CRM click-to-call

Agent girişinden sonra yalnızca `127.0.0.1` üzerinde yerel bir HTTP endpoint
başlatılır. Port, softphone içindeki **Ayarlar > CRM Click-to-Call** alanından
değiştirilebilir ve bilgisayarda kalıcı saklanır (varsayılan: `6587`). Arama
yalnızca aktif SIP hesabı `REGISTERED` durumundayken başlatılır.

```text
GET http://127.0.0.1:6587/call?number=05321234567
POST http://127.0.0.1:6587/call
Content-Type: application/json

{"number":"+90 (532) 123-45-67"}
```

Web CRM örneği:

```js
const response = await fetch("http://127.0.0.1:6587/call", {
  method: "POST",
  headers: { "Content-Type": "application/json" },
  body: JSON.stringify({ number: "05321234567" }),
});
const result = await response.json();
if (!response.ok) alert(result.error);
```

Endpoint `GET`, JSON/form `POST` ve tarayıcı `OPTIONS` preflight isteklerini
destekler. Başarılı istek `202`, geçersiz numara `400`, kayıt/meşgul durumu
`409` döndürür. Yanıtlar JSON biçimindedir. Listener tüm ağ arayüzlerine
açılmaz; `localhost`/`127.0.0.1` dışındaki `Host` başlıkları da reddedilir.
Logout veya uygulama kapanışında listener kapatılır.

## Build

Enable Windows Developer Mode first; Flutter uses symbolic links for plugins.

```powershell
start ms-settings:developers
flutter pub get
powershell -ExecutionPolicy Bypass -File scripts\build_pjsip_windows.ps1
flutter test
flutter analyze
flutter build windows --release
```

Executable:

```text
build\windows\x64\runner\Release\Astera_Softphone.exe
(uygulama kodu `Release\data\app.so` içinde; yalnızca .exe tarihine bakmayın)
Paket kopyası: dist\Astera_Softphone_CRM_20261115\
```

The SIP password is never stored in source or the JSON asset. Phase 1 keeps
the password in memory after the user enters it. Application logs are written
under `%LOCALAPPDATA%\AsteraSoftPhone\logs`; credentials are not logged.
`Username / Extension` is used in the SIP identity while `Auth username`
(for example `120_1020`) is used for digest authentication.

## Asterisk verification

```text
asterisk -rvvv
pjsip set logger on
pjsip show endpoint 1001
pjsip show aor 1001
pjsip show contacts
```

`pjsip show registrations` is for Asterisk's outbound registrations and does
not verify a phone registering as endpoint `1001`.

## Known constraints

- A real REGISTER result requires a valid password and network access to the
  configured Asterisk server.
- Android SDK/NDK and the Android native plugin are deferred to Phase 3.
- iOS requires macOS/Xcode and is deferred to Phase 4.
- PJSIP 2.17 has security advisories that must be reviewed or patched before
  production deployment.
- PJSIP GPL/commercial licensing must be resolved before proprietary
  distribution.
# astera_softphone

A new Flutter project.

## Getting Started

This project is a starting point for a Flutter application.

A few resources to get you started if this is your first Flutter project:

- [Learn Flutter](https://docs.flutter.dev/get-started/learn-flutter)
- [Write your first Flutter app](https://docs.flutter.dev/get-started/codelab)
- [Flutter learning resources](https://docs.flutter.dev/reference/learning-resources)

For help getting started with Flutter development, view the
[online documentation](https://docs.flutter.dev/), which offers tutorials,
samples, guidance on mobile development, and a full API reference.
