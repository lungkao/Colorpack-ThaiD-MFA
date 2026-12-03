# Changelog

## 1.0.2 — 2026-12-03

**[TH]**
- หน้าตั้งค่าปลั๊กอินมีกล่องแนะนำวิธีขออนุญาตใช้ ThaiD กับกรมการปกครอง พร้อมลิงก์ digitalid.bora.dopa.go.th/pr
- README เพิ่มขั้นตอนการยื่นขอ (หนังสือขออนุญาต, สัมภาษณ์สำหรับเอกชน, ลงทะเบียน RP Management)

**[EN]**
- Plugin settings now include a box explaining how to apply to DOPA for ThaiD access, linking to digitalid.bora.dopa.go.th/pr.
- README adds the application steps (request letter, interview for private companies, RP Management registration).

## 1.0.1 — 2026-12-03

**[TH]**
- หน้าตั้งค่าปลั๊กอินแสดง Callback URL จริงของเว็บ (ใส่โดเมนให้อัตโนมัติ) พร้อมปุ่มคัดลอก
- เตือนเมื่อ Callback URL ยังไม่เป็น https
- ใช้ชื่อตามมาตรฐาน Joomla: `plg_multifactorauth_colorpack_thaid` (element `colorpack_thaid`)

**[EN]**
- Plugin settings now show this site's real callback URL (domain filled in automatically) with a copy button.
- Warns when the callback URL is not https.
- Follows Joomla naming: `plg_multifactorauth_colorpack_thaid` (element `colorpack_thaid`).

## 1.0.0 — 2026-12-03

**[TH]**
- เปิดตัวครั้งแรก: แกนหลัก PHP สำหรับ ThaiD (OpenID Connect) ที่ไม่พึ่ง Composer และไม่ผูกกับ CMS
- ปลั๊กอิน MFA สำหรับ Joomla 4.2 / 5 / 6: ผูกบัญชีกับ ThaiD และยืนยันตัวตนตอนเข้าสู่ระบบ
- ความปลอดภัย: PKCE, nonce, ตรวจ id_token แบบเข้มงวด, หมุนคีย์ JWKS อัตโนมัติ, ใบยืนยันใช้ครั้งเดียวผูกกับ session
- PDPA: เก็บเฉพาะค่าแฮชของเลขประจำตัว, ขอ scope น้อยที่สุด, ยกเลิก token ทันทีหลังใช้
- Callback URL เดียวใช้ได้ทั้งหน้าบ้านและหลังบ้าน, ภาษาไทย/อังกฤษ, ชุดทดสอบ 19 กรณี

**[EN]**
- First release: Composer-free, CMS-agnostic PHP core for ThaiD (OpenID Connect).
- Joomla 4.2 / 5 / 6 MFA plugin: bind an account to ThaiD and verify at login.
- Security: PKCE, nonce, strict id_token validation, automatic JWKS rotation, single-use session-bound tickets.
- PDPA: stores only a keyed hash of the citizen ID, minimal scope, token revoked right after use.
- One callback URL for frontend and administrator, Thai/English language packs, 19-case test suite.
