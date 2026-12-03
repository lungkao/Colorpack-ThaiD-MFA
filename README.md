# Colorpack ThaiD MFA

[![Buy Me A Coffee](https://img.shields.io/badge/Buy%20me%20a%20coffee-FFDD00?style=for-the-badge&logo=buy-me-a-coffee&logoColor=black)](https://buymeacoffee.com/cheuachatchai)

**[EN]** Multi-factor authentication with **ThaiD** (Thailand's DOPA digital ID) — a framework-agnostic PHP core plus a native Joomla 4.2 / 5 / 6 MFA plugin.
**[TH]** ยืนยันตัวตนหลายขั้นด้วย **ThaiD** (กรมการปกครอง) — แกนหลัก PHP ใช้ได้กับทุกระบบ + ปลั๊กอิน MFA สำหรับ Joomla 4.2 / 5 / 6

---

## [TH] ภาษาไทย

### ทำอะไรได้
- เพิ่ม **ThaiD** เป็นวิธียืนยันตัวตนขั้นที่ 2 ในหน้า "การยืนยันตัวตนหลายขั้น" ของ Joomla ใช้คู่กับแอป Authenticator / Passkey / รหัสสำรองได้
- ผูกบัญชีกับ **คนจริง** ครั้งเดียว ครั้งต่อไปต้องเป็นคนเดิมเท่านั้นจึงผ่าน
- **ไม่เก็บเลขบัตรประชาชน** — เก็บแค่ค่าแฮช HMAC + 4 หลักท้าย
- Callback URL เดียว ใช้ได้ทั้งหน้าบ้านและหลังบ้าน
- ไม่ต้องใช้ Composer ลงบน shared hosting (DirectAdmin / HestiaCP) ได้เลย

### ก่อนติดตั้ง — ขออนุญาตใช้ ThaiD กับกรมการปกครอง
รายละเอียด หลักเกณฑ์ และตัวอย่างหนังสือ: **https://digitalid.bora.dopa.go.th/pr**

1. ทำหนังสือขออนุญาตใช้งาน เรียน อธิบดีกรมการปกครอง ส่งไปที่ สำนักบริหารการทะเบียน 59 หมู่ 11 ต.บึงทองหลาง อ.ลำลูกกา จ.ปทุมธานี 12150 (ใช้ตัวอย่างหนังสือจากหน้าเว็บด้านบน แยกแบบหน่วยงานรัฐ / เอกชน)
   - **เอกชน**: กรมการปกครองจะนัดสัมภาษณ์ทางอีเมล เรื่อง Business, Legal และ Technical (User Journey + Sequence Diagram — ใช้แผนภาพใน `docs/ARCHITECTURE.md` ได้)
2. เมื่ออนุมัติ จะได้หนังสืออนุญาตและคู่มือพัฒนาระบบทางอีเมลของผู้ประสานงาน
3. ลงทะเบียนระบบ **RP Management** (ลิงก์อยู่ในหน้าเว็บด้านบน) เพื่อรับ Client ID, Client Secret, API Key และตั้ง Callback URL
4. Callback URL ที่ต้องใส่ (หลังติดตั้งปลั๊กอิน มีให้คัดลอกในหน้าตั้งค่าพร้อมโดเมนจริง):
   ```
   https://โดเมนของคุณ/index.php?option=com_users&task=callback.callback&method=colorpack_thaid
   ```
3. ต้องการ Joomla 4.2+ , PHP 7.4+ (Joomla 5/6 ใช้ 8.1+) พร้อม `openssl` และ `curl`

### ติดตั้ง
1. ระบบ → ติดตั้งส่วนขยาย → อัปโหลด `plg_multifactorauth_colorpack_thaid-1.0.2.zip`
2. ระบบ → ปลั๊กอิน → **ยืนยันตัวตนหลายขั้น - ThaiD (Colorpack)** → ใส่ Client ID / Secret → เลือก **Sandbox** ก่อน → เปิดใช้งาน
3. ผู้ใช้ไปที่ โปรไฟล์ → การยืนยันตัวตนหลายขั้น → เพิ่ม **ThaiD** → กด "เชื่อมบัญชีกับ ThaiD" → บันทึก
4. ทดสอบผ่านแล้วค่อยเปลี่ยนเป็น **ใช้งานจริง**

> ⚠️ เก็บ **รหัสสำรอง (Backup Codes)** ไว้เสมอ เผื่อ ThaiD ล่มหรือมือถือหาย

### ใช้กับระบบ PHP อื่น
ดู `examples/plain-php/` — ใช้แค่ `core/autoload.php` กับ 2 ไฟล์

### ทดสอบ / สร้างแพ็กเกจ
```bash
php core/tests/run.php   # ทดสอบ 19 กรณี กับ ThaiD จำลอง
./build.sh               # ได้ dist/plg_multifactorauth_colorpack_thaid-<ver>.zip
```

รายละเอียดการวิเคราะห์ ทางเลือก และเหตุผลการออกแบบ: [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md)

---

## [EN] English

### What it does
- Adds **ThaiD** as a second-factor method in Joomla's built-in MFA, alongside authenticator apps, passkeys and backup codes.
- Binds the account to a **real person** once; afterwards only that person passes.
- **Never stores the citizen ID** — only a site-keyed HMAC and the last 4 digits.
- One callback URL serves both the frontend and the administrator.
- No Composer needed; runs on shared hosting.

### Requirements
- Client ID / Client Secret (and API key) issued by DOPA (กรมการปกครอง). How to apply (letter to the Director-General, interview for private companies, then RP Management registration): https://digitalid.bora.dopa.go.th/pr
- Registered callback: `https://your-domain/index.php?option=com_users&task=callback.callback&method=colorpack_thaid`
- Joomla 4.2+, PHP 7.4+ with `openssl` and `curl`

### Install
1. Upload `plg_multifactorauth_colorpack_thaid-1.0.2.zip` via *System → Install → Extensions*.
2. Configure **Multi-factor Authentication - ThaiD (Colorpack)**: Client ID / Secret, start with **Sandbox**, enable.
3. Users add **ThaiD** under *Profile → Multi-factor Authentication*, press "Connect ThaiD", then Save.
4. Switch to **Production** after testing.

### Security design
State and tickets are sealed with AES-256-GCM, PKCE S256 + nonce, strict id_token validation (signature allow-list, iss/aud/azp/exp/iat/nonce), automatic JWKS rotation, single-use session-bound tickets, owner-only binding, internal-only redirects, token revoked right after use, logs free of tokens and IDs. See [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md).

### Things to confirm in the DOPA sandbox
Some provider details are not public. They are settings, not code: PKCE/nonce support, whether/where the API key header is needed, the exact `ial` value format, and whether `pid` arrives in the id_token or only via userinfo (both are handled).

### Project layout
```
core/                 framework-agnostic library (Colorpack\ThaiD\*) + tests
joomla/plg_multifactorauth_colorpack_thaid/   Joomla MFA adapter
examples/plain-php/   minimal integration for any PHP app
docs/ARCHITECTURE.md  research, options, decisions (Thai)
```

---

<div class="cp-footer">
© 2026 บริษัท คัลเลอร์แพค ครีเอชั่น จำกัด (COLORPACK CREATION CO., LTD.) สงวนลิขสิทธิ์ · <a href="https://colorpack.co.th/">colorpack.co.th</a> · Colorpack ThaiD MFA v1.0.2
</div>

License: GNU GPL v2 or later.
