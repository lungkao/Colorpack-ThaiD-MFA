# Colorpack ThaiD MFA — การวิเคราะห์และสถาปัตยกรรม

## 1. ThaiD เปิดให้เชื่อมต่ออย่างไร (สิ่งที่ค้นเจอ)

| เรื่อง | ข้อเท็จจริง |
|---|---|
| โปรโตคอล | OpenID Connect + OAuth 2.0, Authorization Code flow (ตัวอย่างทางการของ ETDA มีทั้ง PHP/CodeIgniter, Python/Flask, C#/.NET) |
| Issuer (จริง) | `https://imauth.bora.dopa.go.th` → discovery ที่ `/.well-known/openid-configuration` |
| Sandbox | `https://imauthsbx.bora.dopa.go.th` |
| สิ่งที่ได้จากกรมการปกครอง | Client ID, Client Secret, API Key, Callback URL ที่ลงทะเบียนไว้ |
| Scope ตัวอย่าง | `openid pid address gender birthdate given_name family_name name … title ial smartcard_code date_of_expiry date_of_issuance` |
| Client auth | Basic `base64(client_id:client_secret)` (ใช้กับ introspect / revoke ในตัวอย่าง) |

**จุดอ่อนในโค้ดตัวอย่างของ ETDA (ที่เราแก้แล้ว):** ไม่ตรวจ `state` ตอน callback, ไม่ใช้ `nonce`, ไม่ใช้ PKCE, ไม่ตรวจ `iss`/`aud`/`exp` ของ id_token — ถ้าเอาไปใช้ตรง ๆ จะโดน login CSRF / token replay ได้

**ยังไม่ยืนยัน (ต้องทดสอบใน sandbox):** ThaiD รองรับ PKCE/nonce หรือไม่, ใช้ API Key กับ endpoint ไหน + header ชื่ออะไร, รูปแบบค่า `ial`. ทั้งหมดนี้จึงทำเป็น **ค่าตั้ง** ไม่ฝังในโค้ด

## 2. เขาใช้ ThaiD กันแบบไหน (3 รูปแบบ)

1. **ThaiD แทน username/password ทั้งหมด (SSO)** — เช่น ประกันสังคม e-Self Service ตั้งแต่ เม.ย. 2569 ต้องเข้าผ่าน ThaiD เท่านั้น
   - ✅ แน่นอนที่สุด ❌ คนที่ไม่มี ThaiD (ต่างชาติ, คนไม่มีสมาร์ทโฟน) เข้าไม่ได้; ทุกครั้งต้องสแกนหน้า; ถ้า DOPA ล่ม = ทั้งเว็บเข้าไม่ได้
2. **ThaiD พิสูจน์ตัวตนครั้งเดียวตอนสมัคร (KYC / identity proofing)** แล้วใช้รหัสผ่าน + OTP ปกติ
   - ✅ ใช้ง่าย ❌ ไม่ได้พิสูจน์ว่า "คนที่ล็อกอินวันนี้" คือคนเดิม
3. **ThaiD เป็นปัจจัยที่สอง / step-up** — ผูกบัญชีกับคนจริงครั้งเดียว แล้วขอ ThaiD ตอนล็อกอินหรือก่อนทำรายการสำคัญ
   - ✅ รู้ตัวคนจริง + ยังมีวิธีสำรอง ❌ ช้ากว่า TOTP นิดหน่อย

## 3. สิ่งที่เรามี → ควรทำแบบไหน

เรามี: เว็บ Joomla 3–6 (+ WordPress) ของหน่วยงานราชการ วัด โรงเรียน, โฮสต์ DirectAdmin / HestiaCP (shared hosting, บางเครื่องไม่มี root, ไม่มี Composer), มี Cloudflare, มีปลั๊กอินความปลอดภัยของเราเอง

**เลือก: แบบที่ 3 — ThaiD เป็น MFA method ตัวหนึ่งในระบบ MFA ของ Joomla เอง** เหตุผล:

- Joomla 4.2+ มีกรอบ MFA ในตัวอยู่แล้ว (TOTP, Passkey, YubiKey, Email, รหัสสำรอง) → เราเสียบ ThaiD เป็นอีกวิธี ไม่ต้องเขียนระบบล็อกอินเอง ไม่ต้อง override อะไร อัปเกรด Joomla แล้วไม่พัง
- ผู้ใช้ **ยังมีวิธีสำรอง** เสมอ (ThaiD ล่ม / มือถือหาย) — แก้ปัญหาใหญ่ที่สุดของแบบที่ 1
- เหมาะกับบัญชีผู้ดูแลเว็บราชการ: รู้ว่า "ใครตัวจริง" กดแก้เว็บ (accountability) โดยไม่ต้องเก็บเลขบัตร
- เปิดทางไปแบบที่ 1/2 ทีหลังได้ เพราะแกนหลัก (core) แยกจาก Joomla

**ไม่ทำ:** รองรับ Joomla 3 (EOL และไม่มี MFA framework) — แนะนำย้ายขึ้น 5/6 ตามที่ทำอยู่แล้ว

## 4. สถาปัตยกรรม

```
┌──────────────────────── core/ (PHP 7.4+, ไม่พึ่ง Composer, ไม่รู้จัก CMS) ───────────────────────┐
│ Config ─ ค่าตั้งทั้งหมด (endpoint/scope/claim เป็นข้อมูล ไม่ใช่โค้ด)                              │
│ ThaiDClient ─ OIDC: discovery(cache) → auth URL (state+nonce+PKCE) → แลก code → ตรวจ id_token     │
│               → userinfo (ถ้าจำเป็น) → ตรวจ IAL → revoke token                                     │
│ JwtVerifier/Jwk ─ RS256/384/512, ES256/384, หมุนคีย์อัตโนมัติ, ห้าม none/HS*                       │
│ Sealer ─ AES-256-GCM ห่อ state/ticket (แยก purpose)   IdentityHasher ─ HMAC เลขบัตร (ไม่เก็บเลขจริง) │
│ Tickets ─ ใบยืนยันผลแบบใช้ครั้งเดียว ผูกกับ session ที่เริ่ม                                         │
│ HttpClientInterface / CacheInterface ─ เปลี่ยนตัว implement ได้                                     │
└──────────────────────────────────────────────────────────────────────────────────────────────────┘
        ▲ adapter บาง ๆ                         ▲ (อนาคต)                    ▲ (อนาคต)
 Joomla 4.2/5/6 MFA plugin              WordPress plugin               ระบบ PHP อื่น / step-up ใน com_membership
```

### ลำดับการทำงาน (ล็อกอิน)

```
ผู้ใช้        Joomla (admin หรือ site)          Callback (site)               ThaiD
  │ ใส่รหัสผ่าน ─▶│
  │◀─ หน้า MFA ───│
  │ กด "ยืนยันด้วย ThaiD" ─▶ start: สุ่ม sn เก็บ hash ใน session
  │                │ ห่อ {uid,rid,ret,sn,nonce,pkce} เป็น state ──────────────────────▶│
  │ สแกน/อนุญาตในแอป ThaiD ──────────────────────────────────────────────────────────▶│
  │                │                              │◀──── code + state ──────────────────│
  │                │                              │ แกะ state, แลก code (PKCE), ตรวจ id_token
  │                │                              │ ออก ticket {ph=HMAC(pid), sn,…} 5 นาที
  │◀──────────── redirect กลับหน้า MFA ?cpthaid_ticket=… ─│
  │ (auto-submit) ─▶ validate: ticket ถูก + uid/rid ตรง + sn ตรง session (แล้วลบทิ้ง) + ph ตรงที่ผูกไว้
  │◀─ เข้าระบบ ────│
```

ทำไม state/ticket ต้อง "ห่อ" แทนเก็บใน session: callback ลงที่หน้าบ้าน แต่ผู้ใช้อาจเริ่มจาก administrator (คนละ session) หรือคนละเซิร์ฟเวอร์ — ลงทะเบียน Callback URL กับกรมการปกครอง **แค่ URL เดียว** ใช้ได้ทั้งหน้าบ้านและหลังบ้าน

## 5. ความปลอดภัย / PDPA

| ภัย | กันด้วย |
|---|---|
| Login CSRF / ใส่ code ของคนอื่น | state ถูกเข้ารหัส+ลงนาม, ticket ต้องตรงกับ session ที่กดเริ่ม |
| ขโมย code กลางทาง | PKCE S256 |
| Replay id_token | nonce + exp/iat + ticket ใช้ครั้งเดียว |
| ปลอม id_token | ตรวจลายเซ็นกับ JWKS, allow-list อัลกอริทึม, ตรวจ iss/aud/azp |
| แอดมินผูก ThaiD ตัวเองให้บัญชีคนอื่น | บันทึกการผูกได้เฉพาะเจ้าของบัญชี |
| Open redirect | ret ต้องเป็น URL ภายในเว็บ (Uri::isInternal) |
| ฐานข้อมูลรั่ว | เก็บแค่ HMAC-SHA256(pid, กุญแจเฉพาะเว็บ) + 4 หลักท้าย, ไม่เก็บชื่อโดยปริยาย |
| เก็บข้อมูลเกินจำเป็น | scope ค่าเริ่มต้น `openid pid` เท่านั้น, revoke access token ทันที, log ไม่มี token/pid |

## 6. ต่อยอด

- **WordPress adapter** — ใช้ core เดิม เปลี่ยนแค่ส่วน session/hook/หน้าจอ (เช่น ต่อกับ Two-Factor plugin หรือ wp-login)
- **Step-up สำหรับรายการสำคัญ** — เช่น ยืนยัน ThaiD ก่อนแก้ข้อมูลสมาชิก/การชำระเงินใน com_membership: เรียก `createAuthorizationUrl(['purpose'=>'stepup', …])` + `Tickets::redeem()` ได้เลย
- **ThaiD-only สำหรับกลุ่มผู้ใช้** (แบบที่ 1) — system plugin บังคับให้ admin group ต้องมี ThaiD
- **ผู้ให้บริการอื่น** — environment = custom ใช้กับ OIDC อื่นได้ (เช่น DGA Digital ID, Google Workspace) โดยไม่แก้โค้ด
- รวมเข้า **Colorpack Shield / security extension** เป็นโมดูลหนึ่ง
