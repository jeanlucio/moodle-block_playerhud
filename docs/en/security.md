# 🔐 Security & Privacy

* Capability-based access control
* Server-side validation of recharge time and limits
* `require_sesskey()` protection
* Moodle External API compliant
* Privacy-aware ranking participation
* Usage & Diagnostics page: aggregate figures only, counted on the site — nothing is sent outside it. A cleanup first saves a JSON copy of the deleted rows, which contains personal data (user IDs and XP), in `moodledata/block_playerhud/orphan_backups/`; it is deleted automatically after 30 days, earlier if an administrator deletes it from the page, and when the plugin is uninstalled

### 🔑 Where the AI keys are stored

* **Personal keys** (each teacher's own) are kept in that teacher's user preferences; **site keys** in the
  plugin settings. Both are stored **encrypted with the site encryption key** (Moodle's `\core\encryption`).
* A saved key is never shown again: the teacher's form only says whether one is saved, and the site settings
  show "set and encrypted" with an edit button. A site key can no longer be revealed on screen.
* Upgrading from an older version encrypts the keys already stored. If the upgrade runs from the command line
  on a site that has no encryption key yet, nothing is changed then, and each key is encrypted the first time
  a page of the site uses it. The command line never creates the encryption key itself.
* A course backup that includes users carries the teachers' keys **encrypted**. Restored on another site, they
  cannot be read there: the teacher sees "saved, but cannot be used — save it again".
* **Moving or restoring the whole site:** take the site encryption key along — `secret/key` in the data
  directory, or `$CFG->secretdataroot` if set. Copying the whole data directory already does it. Without it the
  stored keys cannot be read and have to be saved again; nothing else breaks.
* The privacy export says that a personal key is stored, never the key itself.

### 🛠️ Administrator controls

* **Allow personal AI keys** (on by default) and the capability `block/playerhud:usepersonalkey` (editing
  teachers and managers) decide whether keys saved in the PlayerHUD are used. The capability can be refused
  per role, per course or per block. Keys saved in the AI Hub follow the hub's own settings.
* **Saved personal AI keys** (linked from that setting): counts the saved keys per provider and deletes them
  all after a confirmation. It shows no teacher and no key, and the deletion is recorded in the site log.
* **AI log retention** (365 days by default, 0 keeps everything): a scheduled task deletes older entries.
* **Site administration → Reports → Security checks** shows how many keys are still unencrypted or cannot be
  read.

### 🧾 What is recorded

* **AI log** (`block_playerhud_ai_logs`): what was generated, by whom and with which provider, for the AI
  report and the diagnostics page. Kept for the retention set above.
* **Failed AI requests** go to Moodle's standard log: the provider, the key tier, how long it took and the
  provider's own error message. Never the prompt or the key. Kept as long as the site's log settings say.

## 🔎 Third-party Service Disclosure

PlayerHUD includes optional AI-powered features: a **Content Generator** (items, chapters, class backstories) and a **Game Master Assistant** (a conversational chat for teachers that can also trigger game actions).

### Is the AI feature required?

No. The plugin works fully without any external AI service.
All content can be created manually inside Moodle.
The AI features are productivity tools — the assistant also accepts confirmation before saving anything.

### AI Provider Chain

PlayerHUD resolves the AI provider **tier by tier**, following the shared PlayerGames
ecosystem ladder. An explicitly configured key always wins over the institutional
default; `core_ai` sits at the bottom.

**Resolution ladder (highest priority first):**

| Tier | Source |
|------|--------|
| 1 | **Own personal key** — teacher’s own key set in PlayerHUD (*Configurações* tab → API keys) |
| 2 | **Hub personal key** — teacher’s own key set in **local_aihub** (if installed) |
| 3 | **Own site key** — admin key set in PlayerHUD settings |
| 4 | **Hub site key** — admin key set in **local_aihub** settings (if installed) |
| 5 | **Moodle `core_ai`** — providers configured in *Site administration → AI → AI providers*. No API key stored in PlayerHUD. |

**Tier-first, not provider-first.** Each tier above is evaluated as a whole: the
first tier that holds *any* key is used exclusively. So a teacher’s own personal key
(tier 1) always wins over a hub key (tier 2) — even a hub key for a higher-priority
provider. For example, a teacher’s own custom-endpoint key is not overridden by a
Gemini key that happens to live in the hub. `core_ai` is consulted only when no tier
holds a key.

**Within the chosen tier**, the direct providers are tried in the order Gemini →
Groq → OpenAI-compatible (first key found is used; if its call fails, the next is tried).

**The course switch comes before every tier.** Where a course turned off "Allow AI tools for this
course" (Moodle 5.1+), the AI tools are not offered there and the server refuses a generation or
assistant request before choosing a tier, so no key, the AI Hub included, and no `core_ai` provider
receives anything — even through a direct web service call.

This also means: if a teacher configured their own key in the AI Hub,
PlayerHUD uses it automatically — no need to re-enter the key in PlayerHUD.

### Supported Direct Providers

- **Google Gemini** — https://ai.google.dev/
- **Groq** — https://console.groq.com/
- **OpenAI-compatible APIs** — Any provider that follows the OpenAI API format (e.g. OpenRouter, self-hosted models via LM Studio, Ollama proxy, etc.)

These services operate under their own terms of service and privacy policies.

### How to obtain an API key

API keys must be created directly on the provider’s official website:

- Google Gemini: https://ai.google.dev/
- Groq: https://console.groq.com/
- OpenAI-compatible: refer to your specific provider’s documentation

Both Gemini and Groq currently offer free usage tiers. However, pricing policies may change and paid plans may apply depending on usage limits.

The PlayerHUD plugin does not provide API keys.

### Where API keys are configured

API keys may be configured through any of the following sources (in decreasing priority):

1. **PlayerHUD personal key** — set by each teacher individually in the *Configurações* tab of the management panel.
2. **AI Hub personal key** — set by each teacher in *local_aihub → My AI keys* (if the hub is installed).
3. **PlayerHUD site key** — set by the site admin in *Site administration → Plugins → Blocks → PlayerHUD*.
4. **AI Hub site key** — set by the site admin in *local_aihub* settings (if the hub is installed).
5. **Moodle `core_ai`** — configured by the site admin in *Site administration → AI → AI providers* (no key stored in PlayerHUD; used only when no key above is set).

### Data Transmission

When the AI feature is used, user-entered prompts are transmitted to the selected provider for processing.

The plugin:
- Does not store prompts or conversation history (chat history is session-only, in the browser)
- Does not store raw AI responses
- Only stores the game objects created inside Moodle (items, quests, chapters)

No external communication occurs unless an AI feature is explicitly used.

**No student data is added to a prompt.** What reaches the provider is the teacher's own text and the course's
game content (course name, items, quests). An automated test builds every prompt the plugin can send, in a
course whose students have names, e-mail, XP and items, and fails if any of it appears. What a teacher types is
sent as typed, so personal data about students should not be pasted into a prompt.

The provider may be outside your country, and some providers may use the content they receive to improve their
services, especially on free plans: check the chosen provider's terms of use and privacy policy.

**Compliance with data-protection laws such as LGPD or GDPR is the responsibility of the institution that runs
the site.** PlayerHUD provides the controls described on this page.

### Demo Credentials

Not applicable — PlayerHUD requires no credentials to install or use. Every AI feature is
entirely opt-in and the block works fully without any key configured.
