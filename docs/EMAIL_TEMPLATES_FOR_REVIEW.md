# Email Templates for Organizer Review (Purple Festival Gujarat 2027)

> **Status**: `DRAFT — PENDING ORGANIZER APPROVAL (Satish Kapoor / Secretariat)`  
> Do not send live bulk emails until copy, Day 1–3 finalized schedule details, and Resend sender domain verification are signed off.  
> **Privacy Guarantee**: All templates strip disability disclosures, medical notes, emergency contact phones, and internal admin notes automatically.

---

## Template 1 — Registration Thank-You Acknowledgement (`DELEGATE_REGISTRATION_ACKNOWLEDGEMENT`)

* **Trigger**: Immediately upon successful Delegate registration.
* **Subject**: `Thank You for Registering ({{registrationCode}}) — Purple Festival Gujarat 2027`
* **Heading**: `Thank You for Registering!`
* **Body**:
  > Dear **{{fullName}}**,
  >
  > Thank you for registering as a Delegate for **Purple Festival Gujarat 2027** (**28–30 January 2027, Vadodara, Gujarat**) — *Celebrating Ability, Building an Inclusive Gujarat*.
  >
  > Your official Registration ID is **{{registrationCode}}**. A separate email containing the Day 1–3 festival schedule overview and your individualized check-in QR code will also be delivered to this email address.
  >
  > **Card**: Official Registration ID (`{{registrationCode}}`), Category (`Delegate`), Status (`CONFIRMED`).
  > **Footer**: Festival Secretariat contact (`purplefestivalgujarat@gmail.com`).

---

## Template 2 — Festival Schedule (Day 1–3) + Individual Check-In QR (`DELEGATE_AGENDA_AND_QR`)

* **Trigger**: Queued upon confirmed Delegate registration (and reusable when finalized Day 1–3 schedule is published).
* **Subject**: `Your Festival Schedule & Check-In QR Pass ({{registrationCode}}) — Purple Festival Gujarat 2027`
* **Heading**: `Your 3-Day Schedule & Event-Day QR Pass`
* **Body**:
  > Dear **{{fullName}}**,
  >
  > Here is your individualized event-day **QR pass** along with the overview of events scheduled across **Day 1 (Thu, 28 Jan 2027)**, **Day 2 (Fri, 29 Jan 2027)**, and **Day 3 (Sat, 30 Jan 2027)** in Vadodara, Gujarat.
  >
  > **3-Day Festival Schedule Summary (dynamically populated from published CMS schedule; unconfirmed slots marked TBC):**
  > `{{agendaSummary}}`
  >
  > **Individualized QR Code Block**: Self-hosted inline ISO/IEC 18004 QR code encoding ONLY an opaque HMAC-SHA256 token (`PFG27.<nonce>.<sig>`) containing **zero personal or disability data**. Present this QR code, your Registration ID (`{{registrationCode}}`), or your registered mobile number at the Registration Desk.

---

## Template 3 — Exhibitor Application Acknowledgement (`EXHIBITOR_APPLICATION_RECEIVED`)

* **Trigger**: Upon Exhibitor stall submission (prior to or without live payment).
* **Subject**: `Exhibitor Application Received ({{registrationCode}}) — Purple Festival Gujarat 2027`
* **Heading**: `Exhibitor Stall Application Received`
* **Body**:
  > Dear **{{fullName}}**,
  >
  > Thank you for submitting an Exhibitor stall application for **{{organizationName}}** under the **{{stallCategory}}** pavilion for Purple Festival Gujarat 2027 (28–30 January 2027, Vadodara).
  >
  > Your reference Registration ID is **{{registrationCode}}**. Our Secretariat will communicate confirmed stall allotment and payment details once finalised.

---

## Template 4 — Exhibitor Payment Confirmation & Receipt (`EXHIBITOR_PAYMENT_RECEIPT`)

* **Trigger**: Strictly after server-side Razorpay signature/webhook verification (`CAPTURED`).
* **Subject**: `Payment Receipt {{receiptNumber}} ({{registrationCode}}) — Purple Festival Gujarat 2027`
* **Heading**: `Exhibitor Payment Confirmed & Receipt Issued`
* **Body**:
  > Dear **{{fullName}}**,
  >
  > We confirm receipt of your stall registration payment for **{{organizationName}}** for Purple Festival Gujarat 2027 (28–30 January 2027, Vadodara).
  >
  > **Receipt Number**: `{{receiptNumber}}` | **Amount Verified**: `INR {{amountInr}}` | **Razorpay Payment ID**: `{{providerPaymentId}}` | **Registration ID**: `{{registrationCode}}`
  >
  > Includes individualized event-day QR pass for exhibitor check-in.
