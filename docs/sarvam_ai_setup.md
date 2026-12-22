# Sri Shringarr Sarvam AI Hybrid Setup Guide (`~₹3.00–₹3.50/min`)

You can switch between **ElevenLabs** (ultra-luxury voice, ~₹9.30/min) and **Sarvam AI** (native Hindi/Hinglish/Marathi/Gujarati, ~₹3.00–₹3.50/min) anytime right inside **`new_admin → Voice AI Studio`**.

---

## Mode A — Instant In-Admin Hybrid Voice Test (Takes 2 Minutes!)
Works **immediately** with just **one Sarvam Model API Key** (`api.sarvam.ai`):
1. Create an account at **https://dashboard.sarvam.ai** and generate an **API Subscription Key**.
2. Paste it into **`new_admin → Voice AI Studio → Phones & Settings → Sarvam Model API Key`**.
3. Switch the header toggle to **`Sarvam AI`** → open **`Live Test Console`**.
4. Your browser captures Hindi/Hinglish/English speech → **Sarvam `saaras:v4` STT** (`codemix`) → **Gemini 3.5 Flash** (live Sri Shringarr SKU prices, closed-Monday rule, short Tara intro, **`विले पार्ले`** pronunciation!) → **Sarvam `bulbul:v3` / `bulbul:v4-flash` Indian voice** plays straight back!

---

## Mode B — Full Phone Calling via Sarvam Samvaad (`indus.sarvam.ai/samvaad`)
For real `+91` outbound & inbound phone calls at **₹3.00–₹3.50/min bundled**:
1. Open **https://indus.sarvam.ai/samvaad** and create a Voice Agent (`Tara - Sri Shringarr`):
   - **Greeting:** `Hi, I am Tara from Sri Shringarr Fashion Studio. Am I talking to {{customer_name}}?`
   - **Language:** Hindi / Hinglish + English auto-detect (`विले पार्ले ईस्ट` pronunciation works natively on Sarvam!).
2. Add the **same 5 HTTP Custom Tools** already live on `srishringarr.com`:
   - Auth header: `X-Voice-Token: <copy from new_admin → Phones & Settings>`
   - `POST https://srishringarr.com/API/v1/voice-agent-webhook.php?tool=lead_context`
   - `POST https://srishringarr.com/API/v1/voice-agent-webhook.php?tool=lookup_product`
   - `POST https://srishringarr.com/API/v1/voice-agent-webhook.php?tool=check_slots`
   - `POST https://srishringarr.com/API/v1/voice-agent-webhook.php?tool=book_trial`
   - `POST https://srishringarr.com/API/v1/voice-agent-webhook.php?tool=send_whatsapp_link`
3. Set the **Post-Call Webhook URL** in Samvaad to:
   - `https://srishringarr.com/API/v1/voice-agent-webhook.php?provider=sarvam`
   - Header: `X-Voice-Token: <same token>`
4. Copy **Samvaad API Key**, **Org ID**, **Workspace ID**, **App ID**, **Connection ID**, and **Agent Phone Number** into **`new_admin → Voice AI Studio → Phones & Settings → Sarvam AI`**.
5. Every call recording, transcript, Gemini lead update, and **`AI To-Do`** flows into the **exact same `new_admin` CRM** with a **`Sarvam AI`** badge!
