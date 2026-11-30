<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace block_playerhud\ai;

/**
 * AI Content Generator class.
 *
 * Handles interactions with Generative AI APIs to create game content.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generator {
    /** @var string System role instruction for item generation. */
    private const PROMPT_ROLE_ITEM = 'Act as a creative item designer for an educational game,'
        . ' matching whatever narrative tone is requested.';

    /** @var string Item generation rules sent as system instruction. */
    private const PROMPT_RULES_ITEM = 'IMPORTANT: If a narrative tone is given below, fully embrace it —'
        . ' including fantasy, sci-fi, or mystery elements as appropriate; the item does NOT need to be a'
        . ' real-world object. If no narrative tone is given, keep the description factual, realistic, and'
        . ' educational, and do NOT invent fantasy stories or "lore".'
        . ' RULES: 1. The "name" must be short (maximum 4 words).'
        . ' 2. The "description" must be extremely concise and direct (maximum 150 characters).'
        . ' 3. Do NOT mention XP, levels, or game mechanics explicitly in the text.'
        . ' 4. The "emoji" field must be a single Unicode emoji that visually represents the item;'
        . ' choose it thematically and never use 📦 unless the item is literally a box or package.';

    /** @var string JSON format instruction appended to every item generation prompt. */
    private const PROMPT_JSON_INSTRUCTION = 'Return ONLY valid JSON following this structure:';

    /** @var string Context hint for common/introductory items. */
    private const PROMPT_CTX_EASY = 'Context: The game needs common or introductory items.';

    /** @var string Context hint for rare/high-value items. */
    private const PROMPT_CTX_HARD = 'Context: The game needs high-value (rare/complex) items.';

    /**
     * @var int Seconds a single provider request may take, answer included. Without a limit a provider that
     *          accepts the connection and never answers (an overloaded Gemini does) holds the whole step for as
     *          long as it keeps the connection open, with the next provider never tried: PHP's max_execution_time
     *          does not count time spent waiting on Linux. Generous because it also covers the time the model
     *          spends writing a long answer such as a story chapter.
     */
    protected const HTTP_TIMEOUT = 90;

    /**
     * @var int Output room asked of Groq. Its reasoning model spends this room on thinking before it writes, and with
     *          the provider's default a story chapter often ran out: an empty answer refused as invalid JSON, or a
     *          chapter cut in half. Raised rather than lowering the reasoning, which made stories shorter.
     */
    protected const GROQ_MAX_COMPLETION_TOKENS = 6000;

    /** @var int Most seconds one Groq call waits, all its retries together, before giving up on it. */
    protected const MAX_RETRY_WAIT = 60;

    /** @var int Most times one Groq call is tried again after a "too many requests" answer. */
    protected const MAX_RATE_LIMIT_RETRIES = 2;

    /** @var int A request that takes this many seconds to fail is not sent to that provider again. */
    protected const SLOW_FAILURE_SECONDS = 30;

    /** @var int The block instance ID. */
    protected $instanceid;

    /** @var \stdClass The block configuration. */
    protected $config;

    /** @var \context The context of the page the block instance is added to. */
    protected \context $context;

    /** @var string[] Failure message of each provider that took long to fail, by provider name. */
    private array $slowfailures = [];

    /**
     * Constructor.
     *
     * @param int $instanceid The block instance ID.
     */
    public function __construct(int $instanceid) {
        global $DB;
        $this->instanceid = $instanceid;
        $bi = $DB->get_record('block_instances', ['id' => $instanceid], '*', MUST_EXIST);
        $this->config = \block_playerhud\utils::get_block_config($bi);
        // The block's own context (CONTEXT_BLOCK) is not one of the levels core_ai's
        // per-course toggle checks — use the context of the page it is added to instead
        // (course, course category, or course module), exactly what is_action_enabled_in_context()
        // expects.
        $this->context = \context::instance_by_id((int) $bi->parentcontextid);
    }

    /**
     * Generates items via AI.
     *
     * @param string $mode Generation mode (e.g., 'item').
     * @param string $theme The theme for generation.
     * @param int $xp Target XP value.
     * @param bool $createdrop Whether to create a drop location.
     * @param array $extraoptions Additional options for drops, balancing and 'tone'.
     * @param int $amount Number of items to generate.
     * @return array Result array with success status and data.
     * @throws \moodle_exception If API keys are missing or parsing fails.
     */
    public function generate(
        string $mode,
        string $theme,
        int $xp,
        bool $createdrop,
        array $extraoptions = [],
        int $amount = 1
    ): array {
        global $DB;

        // 2. Infinite Rule.
        $isinfinitedrop = $createdrop &&
            isset($extraoptions['drop_max']) &&
            ((int)$extraoptions['drop_max'] === 0);

        if ($isinfinitedrop) {
            $xp = 0;
        }

        // 3. XP Logic.
        $balance = $extraoptions['balance_context'] ?? null;
        if ($xp < 0 && !$isinfinitedrop && $balance) {
            if ($balance['gap'] > 2000) {
                $xp = rand(150, 300);
            } else if ($balance['gap'] > 500) {
                $xp = rand(80, 150);
            } else if ($balance['gap'] > 0) {
                $xp = rand(30, 80);
            } else {
                $xp = rand(10, 30);
            }
        } else if ($xp < 0 && !$isinfinitedrop) {
            $xp = rand(10, 200);
        }

        // 4. Build Prompt.
        $tone = (string)($extraoptions['tone'] ?? '');
        $parts = $this->build_prompt($mode, $theme, $xp, $balance, $amount, $tone);

        // 5. Call API.
        $result = $this->call_with_fallback($parts, 'item');

        // 6. Parse JSON.
        $jsonraw = $result['data'];
        // Backticks in strings are not recommended, using hex code \x60 instead.
        $cleanjson = preg_replace('/^\x60{3}json|\x60{3}$/m', '', $jsonraw);
        $aidata = json_decode($cleanjson, true);

        if (!$aidata || !is_array($aidata)) {
            // Error: Parsing failed.
            throw new \moodle_exception('ai_error_parsing', 'block_playerhud');
        }

        // Normalization.
        if ($amount == 1 && isset($aidata['name'])) {
            $itemstosave = [$aidata];
        } else if (isset($aidata['items']) && is_array($aidata['items'])) {
            $itemstosave = $aidata['items'];
        } else if (isset($aidata['item']) && is_array($aidata['item'])) {
            $itemstosave = [$aidata['item']];
        } else if (isset($aidata[0]['name'])) {
            $itemstosave = $aidata;
        } else {
            $itemstosave = [$aidata];
        }

        // The answer is untrusted: keep only entries shaped like an item (an object with a name),
        // so a stray string or a nameless entry can neither crash nor create an empty item.
        $itemstosave = array_values(array_filter(
            $itemstosave,
            fn($entry) => is_array($entry) && trim($this->scalar_text($entry['name'] ?? null)) !== ''
        ));
        if (empty($itemstosave)) {
            throw new \moodle_exception('ai_error_parsing', 'block_playerhud');
        }

        // 7. Save Loop.
        if ($mode === 'item') {
            $creatednames = [];
            $createditemids = [];
            $createddropids = [];
            $lastdropcode = '';

            // All-or-nothing: a failure on the third item must not leave the first two behind.
            $transaction = $DB->start_delegated_transaction();
            foreach ($itemstosave as $singleitemdata) {
                if (count($creatednames) >= $amount) {
                    break;
                }

                $saved = $this->save_item(
                    $singleitemdata,
                    $xp,
                    $createdrop,
                    $result['provider'],
                    $extraoptions
                );
                $creatednames[] = $saved['item_name'];
                $createditemids[] = $saved['item_id'];
                if ($saved['drop_id'] !== null) {
                    $createddropids[] = $saved['drop_id'];
                }
                $lastdropcode = $saved['drop_code'];
            }
            $transaction->allow_commit();

            $response = [
                'success' => true,
                'created_items' => $creatednames,
                'created_item_ids' => $createditemids,
                'created_drop_ids' => $createddropids,
                'item_name' => $creatednames[0],
                'drop_code' => (count($creatednames) == 1) ? $lastdropcode : null,
                'provider' => $result['provider'],
            ];

            // Balance Analysis.
            if ($balance && !$isinfinitedrop) {
                $totaladdedxp = $xp * count($creatednames);

                if ($createdrop) {
                    $dropmult = (int)($extraoptions['drop_max'] ?? 1);
                    if ($dropmult <= 0) {
                        $totaladdedxp = 0;
                    } else {
                        $totaladdedxp *= $dropmult;
                    }
                }

                $newtotal = $balance['current_xp'] + $totaladdedxp;
                $target = $balance['target_xp'];

                if ($totaladdedxp > 0 && $target > 0 && $newtotal > $target) {
                    $ratio = ($newtotal / $target) * 100;
                    $excess = round($ratio - 100);
                    $response['warning_msg'] = get_string('ai_warn_overflow', 'block_playerhud', $excess);
                } else {
                    $response['info_msg'] = get_string('ai_tip_balanced', 'block_playerhud');
                }
            } else if ($isinfinitedrop) {
                $response['info_msg'] = get_string('ai_info_infinite_xp', 'block_playerhud');
            }

            return $response;
        }

        // Unknown mode error.
        return ['success' => false, 'message' => get_string('error_unknown_mode', 'block_playerhud')];
    }

    /**
     * Saves a generated item to the database.
     *
     * @param array $data Item data from AI.
     * @param int $targetxp Target XP value.
     * @param bool $createdrop Whether to create a drop.
     * @param string $provider AI Provider name.
     * @param array $options Additional options.
     * @return array Result with item name, item id, drop code and drop id.
     */
    protected function save_item(
        array $data,
        int $targetxp,
        bool $createdrop,
        string $provider,
        array $options = []
    ): array {
        global $DB;

        // The AI's JSON is untrusted input: coerce to string defensively (a malformed response
        // could hand back an unexpected type) and clamp name to the column's own char(255) limit,
        // same defensive pattern already used for AI story text in wizard_run_step.php.
        $item = new \stdClass();
        $item->blockinstanceid = $this->instanceid;
        $item->name = \core_text::substr($this->scalar_text($data['name'] ?? null), 0, 255);
        $item->description = \block_playerhud\utils::sanitize_rich_description(
            $this->scalar_text($data['description'] ?? null)
        );
        $item->image = \core_text::substr(clean_param($this->scalar_text($data['emoji'] ?? ''), PARAM_TEXT), 0, 255);
        $item->xp = $targetxp;

        $item->enabled = 1;
        $item->maxusage = 1;
        $item->respawntime = 0;
        $item->tradable = 1;
        $item->secret = 0;
        $item->required_class_id = 0;
        $item->timecreated = time();
        $item->timemodified = time();

        $itemid = $DB->insert_record('block_playerhud_items', $item);

        $dropcode = null;
        $dropid = null;
        if ($createdrop) {
            $dropcode = \block_playerhud\utils::generate_drop_code($this->instanceid);
            $drop = new \stdClass();
            $drop->blockinstanceid = $this->instanceid;
            $drop->itemid = $itemid;
            $drop->code = $dropcode;

            // Use default_drop_name if location_name is not provided by AI.
            $fallbackname = clean_param($this->scalar_text($data['location_name'] ?? ''), PARAM_TEXT);
            if ($fallbackname === '') {
                $fallbackname = get_string('default_drop_name', 'block_playerhud');
            }
            $dropname = !empty($options['drop_location']) ? (string) $options['drop_location'] : $fallbackname;
            $drop->name = \core_text::substr($dropname, 0, 255);

            // An unset limit means one collection per student, as the balance analysis in generate()
            // assumes: an infinite drop (0) pays no XP, so defaulting to it would leave an item that
            // shows its XP and never grants it.
            $drop->maxusage = (int)($options['drop_max'] ?? 1);
            $drop->value = max(1, (int)($options['drop_value'] ?? 1));
            $minutes = (int)($options['drop_time'] ?? 0);
            $drop->respawntime = $minutes * 60;
            $drop->timecreated = time();
            $drop->timemodified = time();
            $dropid = (int) $DB->insert_record('block_playerhud_drops', $drop);
        }

        return [
            'success' => true,
            'item_name' => $item->name,
            'item_id' => (int) $itemid,
            'drop_code' => $dropcode,
            'drop_id' => $dropid,
            'provider' => $provider,
        ];
    }

    /**
     * Builds the AI prompt parts (system and user).
     *
     * Splits the prompt into a system instruction (role + rules) and a user
     * message (task + context + JSON schema). This ensures the model treats
     * the rules as hard constraints rather than conversational context.
     *
     * @param string $mode Generation mode.
     * @param string $theme The theme.
     * @param int $xp XP value.
     * @param array|null $balance Balance context.
     * @param int $amount Amount to generate.
     * @param string $tone Optional narrative tone hint (e.g. 'Fantasia Medieval').
     * @return array Associative array with 'system' and 'user' string keys.
     */
    protected function build_prompt(
        string $mode,
        string $theme,
        int $xp,
        ?array $balance = null,
        int $amount = 1,
        string $tone = ''
    ): array {
        if ($mode === 'item') {
            $contextstr = '';
            if ($balance) {
                $contextstr = $balance['gap'] > 0 ? self::PROMPT_CTX_HARD : self::PROMPT_CTX_EASY;
            }

            $tonestr = ($tone !== '') ? "Narrative tone: {$tone}." : '';

            if ($amount > 1) {
                $taskstr = "Create {$amount} distinct items related to the theme: '{$theme}'.";
                $jsonstruct = '{"items":[{"name":"Name","description":"Description...",'
                    . '"emoji":"<emoji>","location_name":"Location"},...]}';
            } else {
                $taskstr = "Create ONE item related to the theme: '{$theme}'.";
                $jsonstruct = '{"name":"Name","description":"Description...",'
                    . '"emoji":"<emoji>","location_name":"Location"}';
            }

            $techxpstr = "Technical Requirement: The internal XP value is {$xp}"
                . ' (Do NOT write this number in the description, it is only for your'
                . ' assessment of item "value" or "rarity").';

            $currentlang = get_string('thislanguage', 'langconfig');
            $langinst = "Reply strictly in the language: {$currentlang}.";

            // Role + rules + tone go to the system slot so the model treats them as hard
            // constraints, not soft hints buried in the user conversation. Tone in particular
            // must sit here: it is what decides whether PROMPT_RULES_ITEM's fantasy/sci-fi
            // allowance or its factual/educational fallback applies.
            $system = implode("\n\n", array_filter([self::PROMPT_ROLE_ITEM, self::PROMPT_RULES_ITEM, $tonestr]));

            $user = implode("\n\n", [
                $taskstr,
                $contextstr,
                $techxpstr,
                self::PROMPT_JSON_INSTRUCTION,
                $jsonstruct,
                $langinst,
            ]);

            return ['system' => $system, 'user' => $user];
        }

        return ['system' => '', 'user' => ''];
    }

    /**
     * Calls the Gemini API.
     *
     * @param array $parts Prompt parts with 'system' and 'user' keys.
     * @param string $key The API key.
     * @return array Response array.
     */
    protected function call_gemini(array $parts, string $key): array {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-flash-latest:generateContent';
        $data = [
            "systemInstruction" => ["parts" => [["text" => $parts['system']]]],
            "contents" => [["parts" => [["text" => $parts['user']]]]],
        ];
        return $this->curl_request(
            $url,
            json_encode($data),
            ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
            'Gemini'
        );
    }

    /**
     * Calls the Groq API.
     *
     * @param array $parts Prompt parts with 'system' and 'user' keys.
     * @param string $key The API key.
     * @return array Response array.
     */
    protected function call_groq(array $parts, string $key): array {
        $url = "https://api.groq.com/openai/v1/chat/completions";
        $data = [
            "model" => "openai/gpt-oss-120b",
            "messages" => [
                ["role" => "system", "content" => $parts['system']],
                ["role" => "user", "content" => $parts['user']],
            ],
            "response_format" => ["type" => "json_object"],
            "max_completion_tokens" => self::GROQ_MAX_COMPLETION_TOKENS,
        ];
        return $this->with_rate_limit_wait(fn(): array => $this->curl_request(
            $url,
            json_encode($data),
            ["Authorization: Bearer $key", "Content-Type: application/json"],
            'Groq'
        ));
    }

    /**
     * Runs a request and, when the provider answers "too many requests" and says how long to wait, waits that long and
     * tries again. The free tiers limit tokens per minute, so a few chapters in a row are refused for some seconds
     * only, and a second refusal can follow a first short wait. All the waits of one call stay within MAX_RETRY_WAIT,
     * which a per-minute window never exceeds; a longer one (a daily quota) is not honoured and the next provider is
     * tried.
     *
     * @param callable $request Returns a curl_request()-shaped result.
     * @return array The last result; the refused ones before it are listed under 'earlier' for the log.
     */
    protected function with_rate_limit_wait(callable $request): array {
        $result = $request();
        $refused = [];
        $waited = 0;
        while (empty($result['success']) && count($refused) < self::MAX_RATE_LIMIT_RETRIES) {
            $wait = (int) ($result['retryafter'] ?? 0);
            if ($wait < 1 || $waited + $wait > self::MAX_RETRY_WAIT) {
                break;
            }
            $this->pause($wait);
            $waited += $wait;
            $refused[] = $result;
            $result = $request();
        }
        if ($refused) {
            $result['earlier'] = $refused;
        }

        return $result;
    }

    /**
     * Waits before a retry. A method so a test does not have to sleep.
     *
     * @param int $seconds Seconds to wait.
     * @return void
     */
    protected function pause(int $seconds): void {
        sleep($seconds);
    }

    /**
     * Calls any OpenAI-compatible API provider.
     *
     * Works with OpenAI, DeepSeek, Alibaba Qwen, Mistral, OpenRouter, Ollama, and others
     * that expose the standard /v1/chat/completions endpoint.
     *
     * @param array $parts Prompt parts with 'system' and 'user' keys.
     * @param string $key The API key.
     * @param string $baseurl The provider base URL (e.g. https://api.openai.com).
     * @param string $model The model identifier (e.g. gpt-4o-mini).
     * @return array Response array.
     */
    protected function call_openai_compatible(array $parts, string $key, string $baseurl, string $model): array {
        $url = $baseurl;
        $data = [
            "model" => !empty($model) ? $model : 'gpt-4o-mini',
            "messages" => [
                ["role" => "system", "content" => $parts['system']],
                ["role" => "user", "content" => $parts['user']],
            ],
            "response_format" => ["type" => "json_object"],
        ];
        return $this->curl_request(
            $url,
            json_encode($data),
            ["Authorization: Bearer $key", "Content-Type: application/json"],
            \block_playerhud\utils::PROVIDER_CUSTOM
        );
    }

    /**
     * Loads AI API keys following the canonical ecosystem ladder, tier by tier:
     *
     *   1. own personal (PlayerHUD prefs)
     *   2. hub personal (local_aihub)
     *   3. own site     (PlayerHUD config)
     *   4. hub site     (local_aihub)
     *
     * Each tier is resolved as a whole: the first tier that holds any provider key
     * is used exclusively (so an own personal key always wins over a hub key, even
     * for a different provider). core_ai is the institutional default and is
     * consulted by the caller only when no tier holds a key. The hub tiers are
     * skipped when local_aihub is absent, and the hub personal tier also when the hub does not
     * allow this user personal keys.
     *
     * @return array Keys [geminikey, groqkey, openaikey, openaiurl, openaimodel, keysource].
     *               keysource is 'own_personal', 'hub_personal', 'own_site', 'hub_site' or ''.
     */
    protected function load_api_keys(): array {
        $hubinstalled = class_exists(\local_aihub\local\keys::class);

        $tiers = [];

        // Tier 1: own personal (PlayerHUD user preferences). Only when the administrator lets this user use
        // personal keys here (site switch and capability): a key saved before that was turned off is not used,
        // and the ladder moves on as if the teacher had none.
        if (\block_playerhud\local\personal_keys::allowed($this->instanceid)) {
            $tiers[] = [
                'source' => 'own_personal',
                // Sealed keys are opened here; one that cannot be read counts as no key.
                'keys' => [
                    \block_playerhud\local\key_store::get_personal('gemini'),
                    \block_playerhud\local\key_store::get_personal('groq'),
                    \block_playerhud\local\key_store::get_personal('openai'),
                    (string) get_user_preferences('block_playerhud_openai_url', ''),
                    (string) get_user_preferences('block_playerhud_openai_model', ''),
                ],
            ];
        }

        // Tier 2: hub personal. URL and model prefer the hub's personal values,
        // falling back to the hub's site defaults when the user has not set them.
        // Only when the hub lets this user use personal keys at all (site switch and capability):
        // a key stored before the administrator turned that off must not keep being used.
        if ($hubinstalled && \local_aihub\local\keys::personal_keys_allowed()) {
            $hubpersonalurl = \local_aihub\local\keys::get_personal_openai_url();
            $hubpersonalmodel = \local_aihub\local\keys::get_personal_openai_model();
            $tiers[] = [
                'source' => 'hub_personal',
                'keys' => [
                    \local_aihub\local\keys::get_personal_key('gemini'),
                    \local_aihub\local\keys::get_personal_key('groq'),
                    \local_aihub\local\keys::get_personal_key('openai'),
                    $hubpersonalurl !== '' ? $hubpersonalurl : \local_aihub\local\keys::get_openai_baseurl(),
                    $hubpersonalmodel !== '' ? $hubpersonalmodel : \local_aihub\local\keys::get_openai_model(),
                ],
            ];
        }

        // Tier 3: own site (PlayerHUD config).
        $tiers[] = [
            'source' => 'own_site',
            'keys' => [
                \block_playerhud\local\key_store::get_site('gemini'),
                \block_playerhud\local\key_store::get_site('groq'),
                \block_playerhud\local\key_store::get_site('openai'),
                (string) get_config('block_playerhud', 'openai_baseurl'),
                (string) get_config('block_playerhud', 'openai_model'),
            ],
        ];

        // Tier 4: hub site.
        if ($hubinstalled) {
            $tiers[] = [
                'source' => 'hub_site',
                'keys' => [
                    \local_aihub\local\keys::get_site_key('gemini'),
                    \local_aihub\local\keys::get_site_key('groq'),
                    \local_aihub\local\keys::get_site_key('openai'),
                    \local_aihub\local\keys::get_openai_baseurl(),
                    \local_aihub\local\keys::get_openai_model(),
                ],
            ];
        }

        // Use the first tier that holds any provider key.
        $geminikey = $groqkey = $openaikey = $openaiurl = $openaimodel = '';
        $keysource = '';
        foreach ($tiers as $tier) {
            [$gemini, $groq, $openai, $openaiurltier, $openaimodeltier] = $tier['keys'];
            if ($gemini !== '' || $groq !== '' || $openai !== '') {
                $geminikey = $gemini;
                $groqkey = $groq;
                $openaikey = $openai;
                $openaiurl = $openaiurltier;
                $openaimodel = $openaimodeltier;
                $keysource = $tier['source'];
                break;
            }
        }

        // Reject URLs that could be used to probe internal network addresses (SSRF).
        if ($openaiurl !== '' && !$this->is_safe_url($openaiurl)) {
            $openaiurl = '';
        }
        if ($openaiurl !== '') {
            $openaiurl = $this->resolve_openai_url($openaiurl);
        }

        return [$geminikey, $groqkey, $openaikey, $openaiurl, $openaimodel, $keysource];
    }

    /**
     * Ensures the URL ends with /chat/completions.
     *
     * Providers that follow the OpenAI-compatible standard always expose this path.
     * Users who supply only a base URL (e.g. https://integrate.api.nvidia.com/v1)
     * get the suffix appended automatically; users who already include it are unaffected.
     *
     * @param string $url The configured endpoint URL.
     * @return string URL guaranteed to end with /chat/completions.
     */
    private function resolve_openai_url(string $url): string {
        if (!str_ends_with($url, '/chat/completions')) {
            $url = rtrim($url, '/') . '/chat/completions';
        }
        return $url;
    }

    /**
     * Tells whether a URL may be saved as a personal OpenAI-compatible endpoint.
     *
     * The same check that every request applies, so an endpoint a request would refuse (plain http,
     * localhost, a private network, a host that does not resolve) is refused when it is typed instead
     * of being saved and then ignored without a word.
     *
     * @param string $url The endpoint as it would be stored.
     * @return bool True when requests may be sent to it.
     */
    public function is_endpoint_allowed(string $url): bool {
        return $this->is_safe_url($url);
    }

    /**
     * Returns true only if the URL is safe to use as an external AI endpoint.
     *
     * Enforces HTTPS and blocks loopback, link-local, and RFC-1918 private addresses
     * to prevent Server-Side Request Forgery (SSRF) via teacher-configured endpoints.
     *
     * @param string $url The URL to validate.
     * @return bool True if safe; false otherwise.
     */
    private function is_safe_url(string $url): bool {
        $parsed = parse_url($url);
        if (!$parsed || ($parsed['scheme'] ?? '') !== 'https') {
            return false;
        }
        // An IPv6 literal comes out of parse_url() wrapped in brackets, which filter_var() rejects.
        $host = trim($parsed['host'] ?? '', '[]');
        if (empty($host)) {
            return false;
        }
        if (in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true)) {
            return false;
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP);
        if ($ip !== false) {
            // Block private and reserved IP ranges (RFC-1918, loopback, link-local, etc.).
            $ispublic = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
            if ($ispublic === false || $this->is_special_purpose_ip($ip)) {
                return false;
            }
        } else {
            // Hostname: resolve all A/AAAA records and re-apply the private/reserved check
            // to prevent DNS rebinding attacks where a public domain resolves to an internal IP.
            $resolvedips = $this->resolve_host_ips($host);
            if (empty($resolvedips)) {
                // Fail closed: a host that does not resolve to any A/AAAA record must never be
                // treated as safe. Without this, a non-canonical IP-literal string that
                // filter_var() rejects but curl's own resolver still accepts as an address (e.g.
                // '127.000.000.1', rejected here for its leading zeros yet connected to
                // 127.0.0.1 by curl) falls through both loops below and reaches the 'return
                // true' at the end of this method untested.
                return false;
            }
            foreach ($resolvedips as $resolvedip) {
                if (!$this->is_public_ip($resolvedip)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Returns true when Moodle core_ai has at least one provider configured for text generation
     * and, on Moodle versions that support it, AI tools are not disabled for this block's page.
     *
     * Compatible with Moodle 4.5+ — the manager is retrieved via the dependency
     * container, which injects the dependencies for the running version.
     *
     * @return bool
     */
    protected function has_core_ai_provider(): bool {
        if (
            !class_exists(\core_ai\manager::class)
            || !class_exists(\core_ai\aiactions\generate_text::class)
        ) {
            return false;
        }
        try {
            $actionclass = \core_ai\aiactions\generate_text::class;
            $manager = \core\di::get(\core_ai\manager::class);
            $providers = $manager->get_providers_for_actions([$actionclass], true);
            if (empty($providers[$actionclass])) {
                return false;
            }
            return $this->action_enabled_in_context($manager, $actionclass);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Checks the per-course/per-module "Enable AI tools" override, when the running Moodle
     * version supports it.
     *
     * core_ai\manager::is_action_enabled_in_context() was added to Moodle core after 4.5
     * (course.enableaitools / course_modules.enableaitools do not exist on 4.5, so the method
     * itself is undefined there). This plugin supports 4.5+5.x, so the check is skipped —
     * never blocking — on versions where the method does not exist, exactly like every other
     * class_exists()/method_exists() guarded integration in this codebase.
     *
     * @param \core_ai\manager $manager The AI manager instance.
     * @param string $actionclass Fully qualified AI action class name.
     * @return bool
     */
    protected function action_enabled_in_context(\core_ai\manager $manager, string $actionclass): bool {
        if (!method_exists($manager, 'is_action_enabled_in_context')) {
            return true;
        }
        return $manager->is_action_enabled_in_context($this->context, $actionclass);
    }

    /**
     * Generates text via the Moodle core_ai subsystem.
     *
     * Combines system and user prompt parts into a single string (core_ai accepts only
     * one prompttext field). Compatible with Moodle 4.5+.
     *
     * @param array $parts Prompt parts with 'system' and 'user' keys.
     * @return array Result with keys: success (bool), data (string), message (string), provider (string).
     */
    protected function call_core_ai(array $parts): array {
        global $USER;
        try {
            $fullprompt = trim($parts['system'] . "\n\n" . $parts['user']);
            $actionclass = \core_ai\aiactions\generate_text::class;
            $manager = \core\di::get(\core_ai\manager::class);
            $providers = $manager->get_providers_for_actions([$actionclass], true);
            if (empty($providers[$actionclass]) || !$this->action_enabled_in_context($manager, $actionclass)) {
                return ['success' => false, 'message' => ''];
            }
            $action = new \core_ai\aiactions\generate_text(
                contextid: $this->context->id,
                userid: (int) $USER->id,
                prompttext: $fullprompt,
            );
            $response = $manager->process_action($action);
            if (!$response->get_success()) {
                return ['success' => false, 'message' => get_string('ai_error_coreai_failed', 'block_playerhud')];
            }
            $data = $response->get_response_data();
            $content = $this->scalar_text($data['generatedcontent'] ?? '');
            if ($content === '') {
                return ['success' => false, 'message' => get_string('ai_error_coreai_empty', 'block_playerhud')];
            }
            return ['success' => true, 'data' => $content, 'provider' => \block_playerhud\utils::PROVIDER_COREAI];
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'message' => get_string('ai_error_coreai_exception', 'block_playerhud', $e->getMessage()),
            ];
        }
    }

    /**
     * Calls AI providers following the canonical ladder.
     *
     * The configured key level (personal or site, resolved by load_api_keys) is
     * tried first: Gemini → Groq → OpenAI-compatible. Moodle core_ai is the
     * institutional default and is consulted only when no key is configured at any
     * level, so an explicitly set personal or site key always wins.
     *
     * A provider that takes SLOW_FAILURE_SECONDS or more to fail is skipped by the later calls of
     * this object, so the automatic retry of a wizard step does not make the teacher wait for it
     * again. A quick refusal costs little and may pass the second time, so it is tried again.
     *
     * @param array $parts Prompt parts with 'system' and 'user' keys.
     * @param string $description Short label of what is being generated, reported to the
     *               AI Hub's usage log when a hub-borrowed key serves the request.
     * @return array Result array with keys 'success', 'data', 'provider'.
     * @throws \moodle_exception If all providers fail or no keys are configured.
     */
    protected function call_with_fallback(array $parts, string $description = ''): array {
        [$geminikey, $groqkey, $openaikey, $openaiurl, $openaimodel, $keysource] = $this->load_api_keys();

        $nokeys = empty($geminikey) && empty($groqkey) && empty($openaikey);
        $result = ['success' => false, 'message' => ''];
        $attempts = [];

        $providers = [];
        if (!empty($geminikey)) {
            $providers['Gemini'] = fn(): array => $this->call_gemini($parts, $geminikey);
        }
        if (!empty($groqkey)) {
            $providers['Groq'] = fn(): array => $this->call_groq($parts, $groqkey);
        }
        if (!empty($openaikey) && !empty($openaiurl)) {
            $providers[\block_playerhud\utils::PROVIDER_CUSTOM] = fn(): array => $this->call_openai_compatible(
                $parts,
                $openaikey,
                $openaiurl,
                $openaimodel
            );
        }

        foreach ($providers as $name => $call) {
            if (isset($this->slowfailures[$name])) {
                // The old message is reported only when no provider is asked this time.
                if (!$attempts) {
                    $result['message'] = $this->slowfailures[$name];
                }
                continue;
            }
            $result = $call();
            array_push($attempts, ...($result['earlier'] ?? []));
            $attempts[] = $result;
            if ($result['success']) {
                break;
            }
            if (($result['seconds'] ?? 0) >= self::SLOW_FAILURE_SECONDS) {
                $this->slowfailures[$name] = (string) ($result['message'] ?? '');
            }
        }

        // This class calls providers directly instead of going through
        // local_aihub\ai::generate_text(), so the hub never sees the requests on its
        // own. Report every attempt after the fact so a hub-borrowed key that keeps
        // failing is visible in the site usage report, not just the one that answered.
        $this->report_hub_attempts($attempts, $keysource, $description);
        $this->log_failed_attempts($attempts, $keysource, $description);

        // Bottom of the ladder: Moodle core_ai, only when no key is configured.
        if (!$result['success'] && $nokeys && $this->has_core_ai_provider()) {
            $result = $this->call_core_ai($parts);
        }

        if (!$result['success']) {
            if ($nokeys && empty($result['message'])) {
                throw new \moodle_exception('ai_error_no_keys', 'block_playerhud');
            }
            $errormsg = !empty($result['message']) ?
                $result['message'] :
                get_string('ai_error_no_keys', 'block_playerhud');
            throw new \moodle_exception('ai_error_offline', 'block_playerhud', '', $errormsg);
        }

        return $result;
    }

    /**
     * Reports every provider attempt to the AI Hub's usage log, when the attempts were
     * made with a hub-borrowed key.
     *
     * One row per attempt, not one per request: a hub key that fails on every provider
     * it is tried against would otherwise leave no trace, since call_with_fallback() and
     * chat::send() call providers directly instead of local_aihub\ai::generate_text(),
     * which is what logs automatically. Requests made with a plugin-owned key
     * (own_personal, own_site) are never reported, matching local_aihub\ai::report_usage()
     * being reserved for hub-borrowed keys only.
     *
     * @param array $attempts List of curl_request()-shaped results, one per provider tried.
     * @param string $keysource Tier that supplied the keys, as returned by load_api_keys().
     * @param string $description Short label of what was being generated, for the usage log.
     * @return void
     */
    protected function report_hub_attempts(array $attempts, string $keysource, string $description): void {
        global $USER;

        $hubtiers = ['hub_personal', 'hub_site'];
        if (!in_array($keysource, $hubtiers, true) || !class_exists(\local_aihub\ai::class)) {
            return;
        }

        $tier = $keysource === 'hub_personal' ? 'personal' : 'site';
        foreach ($attempts as $attempt) {
            \local_aihub\ai::report_usage(
                (int) $USER->id,
                'block_playerhud',
                $description,
                (string) ($attempt['provider'] ?? ''),
                '',
                $tier,
                (bool) ($attempt['success'] ?? false),
                (string) ($attempt['message'] ?? '')
            );
        }
    }

    /**
     * Records every provider attempt that failed, whichever tier the key came from.
     *
     * The AI Hub's usage log only sees hub-borrowed keys, so a failure with a personal or site key of this
     * plugin left no trace anywhere and a slow or failing step could not be explained afterwards. The event goes
     * to Moodle's standard log with the provider, the tier, how many seconds the attempt took and the provider's
     * own message (cut short); the prompt and the key are never part of it.
     *
     * @param array $attempts List of curl_request()-shaped results, one per provider tried.
     * @param string $keysource Tier that supplied the keys, as returned by load_api_keys().
     * @param string $description Short label of what was being generated.
     * @return void
     */
    protected function log_failed_attempts(array $attempts, string $keysource, string $description): void {
        foreach ($attempts as $attempt) {
            if (!empty($attempt['success'])) {
                continue;
            }
            \block_playerhud\event\ai_attempt_failed::create([
                'context' => $this->context,
                'other' => [
                    'provider' => (string) ($attempt['provider'] ?? ''),
                    'tier' => $keysource,
                    'seconds' => (float) ($attempt['seconds'] ?? 0),
                    'description' => $description,
                    'message' => \core_text::substr((string) ($attempt['message'] ?? ''), 0, 255),
                ],
            ])->trigger();
        }
    }

    /**
     * Removes a leading "Chapter 2:" from a title the model numbered anyway.
     *
     * The model is not told which chapter it is writing, so its numbers repeat and skip. Only the word for
     * "chapter" in the most common course languages, followed by a number and a separator, counts: a title
     * that merely begins with such a word, or that would be left empty, is kept as it came.
     *
     * @param string $title The title, already cleaned.
     * @return string
     */
    private function without_chapter_number(string $title): string {
        $pattern = '/^\s*(?:chapter|cap[ií]tulo|cap\.|chapitre|kapitel|capitolo)\s*'
            . '(?:\d+|(?-i:[IVX]+))\s*(?::|\||–|—|\.(?=\s)|-(?=\s))\s*/iu';
        $name = trim((string) preg_replace($pattern, '', $title));

        return $name !== '' ? $name : $title;
    }

    /**
     * Tells whether a generated chapter can be played to an end.
     *
     * Two defects reach students and so refuse the chapter: a choice that leads to a scene the answer does not have
     * (it used to be dropped without a word, turning its scene into a false ending), and a scene reachable from the
     * start from which no ending can be reached. Choices without text are ignored here as they are when saved, and a
     * scene nothing leads to does no harm.
     *
     * @param array $scenes Scenes with text, exactly one of them flagged as the start.
     * @return bool
     */
    private function is_story_playable(array $scenes): bool {
        // Same keys as the ones the scenes are saved under.
        $links = [];
        $start = null;
        foreach ($scenes as $scene) {
            $index = (int) ($scene['index'] ?? count($links));
            $targets = [];
            $choices = is_array($scene['choices'] ?? null) ? $scene['choices'] : [];
            foreach ($choices as $choice) {
                if (is_array($choice) && trim((string) $this->scalar_text($choice['text'] ?? null)) !== '') {
                    $targets[] = (int) ($choice['target_index'] ?? -1);
                }
            }
            $links[$index] = $targets;
            if (!empty($scene['is_start'])) {
                $start = $index;
            }
        }

        foreach ($links as $targets) {
            if (array_diff($targets, array_keys($links))) {
                return false;
            }
        }

        // Scenes that can reach an ending: the endings, then whatever leads to one of those.
        $finishing = array_keys(array_filter($links, static fn(array $targets): bool => !$targets));
        do {
            $found = array_keys(array_filter(
                array_diff_key($links, array_flip($finishing)),
                static fn(array $targets): bool => (bool) array_intersect($targets, $finishing)
            ));
            $finishing = array_merge($finishing, $found);
        } while ($found);

        $reached = [];
        $queue = [$start];
        while ($queue) {
            $index = array_pop($queue);
            if ($index === null || isset($reached[$index])) {
                continue;
            }
            $reached[$index] = true;
            $queue = array_merge($queue, $links[$index] ?? []);
        }

        return !array_diff(array_keys($reached), $finishing);
    }

    /**
     * Builds the Class Oracle AI prompt.
     *
     * @param string $theme The theme or description for the class.
     * @return array Prompt parts with 'system' and 'user' keys.
     */
    protected function build_prompt_class_oracle(string $theme): array {
        $currentlang = get_string('thislanguage', 'langconfig');
        $prompt = "You are an RPG game designer for an educational game."
            . " Create a unique character based on the theme: {$theme}."
            . ' Reply ONLY with valid JSON — no markdown, no extra text.'
            . ' Structure: {"name":"character name (max 4 words)",'
            . '"description":"flavour text (max 150 characters)","hp":120,'
            . '"emoji":"<single Unicode emoji that visually represents this character"}'
            . ' Rules for emoji: choose a thematic emoji that matches the character concept'
            . ' (e.g. 🧙 for a wizard, 🏹 for an archer, 🌿 for a nature-based character);'
            . ' never use ⚔️ as default — pick something specific to the character.'
            . "\nGenerate all text content in the language: {$currentlang}.";
        return ['system' => '', 'user' => $prompt];
    }

    /**
     * Builds the Story Generation AI prompt.
     *
     * @param string $theme The story theme or setting.
     * @param array $options Optional mechanics constraints (karma_gain, karma_loss, item_qty).
     * @return array Prompt parts with 'system' and 'user' keys.
     */
    protected function build_prompt_story(string $theme, array $options = []): array {
        $prompt = "You are an interactive story designer for an educational text-adventure game."
            . " Create a branching story chapter based on the theme: {$theme}."
            . " Rules: minimum 6 nodes and at least 2 distinct ending nodes;"
            . " the starting node must have is_start=1;"
            . " branch nodes must have exactly 2 or 3 choices;"
            . ' terminal (ending) nodes must have "choices":[] and contain 2-3 sentences of satisfying'
            . " concluding text that wraps up that narrative path;"
            . " every branch MUST eventually reach a terminal node — do NOT create cycles or dead ends;"
            . " all target_index values must reference valid indexes in this JSON."
            . " The title is only the chapter's own name: never number it and never start it with the word"
            . ' for "chapter", because the course already shows the chapters in order.'
            . " Reply ONLY with valid JSON — no markdown, no extra text."
            . ' Structure: {"title":"chapter name","intro":"one-line summary","nodes":[{"index":0,'
            . '"content":"scene text (2-3 sentences)","is_start":1,'
            . '"choices":[{"text":"choice label (max 60 chars)","target_index":1}]}]}';

        $karmagain = max(0, (int)($options['karma_gain'] ?? 0));
        $karmaloss = max(0, (int)($options['karma_loss'] ?? 0));
        $itemqty   = max(0, (int)($options['item_qty'] ?? 0));

        if ($karmagain > 0 || $karmaloss > 0) {
            $prompt .= "\n\nReputation constraints: add a \"karma_delta\" integer field to every choice object. "
                . "Distribute positive karma_delta values on virtuous choices, totalling approximately +{$karmagain}. "
                . "Distribute negative karma_delta values on questionable choices, totalling approximately -{$karmaloss}. "
                . "Choices with no moral weight should have karma_delta set to 0. "
                . "Terminal nodes have no choices and therefore no karma_delta.";
        }

        if ($itemqty > 0) {
            $prompt .= "\n\nItem cost constraints: add a \"cost_item_qty\" integer field (use 0 for free choices) "
                . "to every choice object. Distribute item costs totalling approximately {$itemqty} "
                . "across key choices where the player must pay a price to proceed.";
        }

        $arcsummary = trim((string) ($options['arc_summary'] ?? ''));
        if ($arcsummary !== '') {
            $prompt .= "\n\nFull story arc, for consistency only — do not restate it, just keep the tone, "
                . "characters and setting coherent with where the story is headed:\n{$arcsummary}";
        }

        $beat = trim((string) ($options['beat'] ?? ''));
        if ($beat !== '') {
            $prompt .= "\n\nThis chapter's specific role in the arc: {$beat}";
        }

        $previouscontext = trim((string) ($options['previous_context'] ?? ''));
        if ($previouscontext !== '') {
            $prompt .= "\n\nContinue directly from the previous chapter, which ended like this:\n"
                . "{$previouscontext}\nKeep character names, tone and setting consistent with it — "
                . 'this is a later chapter, not a new opening.';
        }

        $currentlang = get_string('thislanguage', 'langconfig');
        $prompt .= "\nGenerate all text content in the language: {$currentlang}.";

        return ['system' => '', 'user' => $prompt];
    }

    /**
     * Builds the prompt for generating a multi-chapter story arc outline: one short beat per
     * chapter, so later chapters can be generated individually while staying consistent with a
     * plan that has a real beginning, middle and end — instead of only knowing the immediately
     * previous chapter (a Markov chain that tends to wander over 5+ chapters).
     *
     * @param string $theme The story theme or setting.
     * @param int $chaptercount How many beats to produce, one per chapter.
     * @return array{system: string, user: string} Prompt parts for call_with_fallback().
     */
    protected function build_prompt_story_outline(string $theme, int $chaptercount): array {
        $prompt = "You are an interactive story designer for an educational text-adventure game."
            . " Design a {$chaptercount}-chapter story arc outline based on the theme: {$theme}."
            . ' The arc must have a clear beginning (chapter 1), rising tension through the middle'
            . ' chapters, and a satisfying climax and resolution on the final chapter — do not let'
            . ' the story wander without direction.'
            . ' Reply ONLY with valid JSON — no markdown, no extra text.'
            . ' Structure: {"beats":["one-sentence summary of chapter 1\'s events",'
            . '"one-sentence summary of chapter 2\'s events"]}.'
            . " The \"beats\" array must have exactly {$chaptercount} entries, in chapter order.";

        $currentlang = get_string('thislanguage', 'langconfig');
        $prompt .= "\nGenerate all text content in the language: {$currentlang}.";

        return ['system' => '', 'user' => $prompt];
    }

    /**
     * Generates a story arc outline via AI: one short beat per chapter, used to keep a
     * multi-chapter arc coherent (see build_prompt_story_outline()).
     *
     * @param string $theme The story theme or setting.
     * @param int $chaptercount How many beats to produce, one per chapter.
     * @return array{beats: string[], provider: string} Exactly $chaptercount beats, in order.
     * @throws \moodle_exception If parsing fails, key loading fails, or fewer beats than
     *     requested come back.
     */
    public function generate_story_outline(string $theme, int $chaptercount): array {
        $prompt = $this->build_prompt_story_outline($theme, $chaptercount);
        $result = $this->call_with_fallback($prompt, 'story');

        // Backtick markdown cleanup.
        $cleanjson = preg_replace('/^\x60{3}json|\x60{3}$/m', '', $result['data']);
        $aidata = json_decode($cleanjson, true);

        if (!is_array($aidata) || empty($aidata['beats']) || !is_array($aidata['beats'])) {
            throw new \moodle_exception('ai_error_parsing', 'block_playerhud');
        }

        // Every beat becomes prompt text later, so keep only plain strings.
        $beats = array_values(array_filter(
            array_map(fn($beat) => trim($this->scalar_text($beat)), $aidata['beats']),
            static fn(string $beat) => $beat !== ''
        ));
        if (count($beats) < $chaptercount) {
            throw new \moodle_exception('ai_error_parsing', 'block_playerhud');
        }

        return [
            'beats' => array_slice($beats, 0, $chaptercount),
            'provider' => $result['provider'],
        ];
    }

    /**
     * Generates an RPG class via the Class Oracle AI and saves it to the database.
     *
     * @param string $theme The theme or description for the class.
     * @return array Result array with 'success', 'class_name', and 'provider'.
     * @throws \moodle_exception If API keys are missing or parsing fails.
     */
    public function generate_class(string $theme): array {
        global $DB;

        $prompt = $this->build_prompt_class_oracle($theme);
        $result = $this->call_with_fallback($prompt, 'class');

        // Backtick markdown cleanup.
        $cleanjson = preg_replace('/^\x60{3}json|\x60{3}$/m', '', $result['data']);
        $aidata = json_decode($cleanjson, true);

        // Normalize first: some models wrap the class in an array or in a "classes" list.
        if (is_array($aidata)) {
            if (isset($aidata[0])) {
                $aidata = $aidata[0];
            } else if (isset($aidata['classes'][0])) {
                $aidata = $aidata['classes'][0];
            }
        }

        if (!is_array($aidata) || empty($aidata['name'])) {
            throw new \moodle_exception('ai_error_parsing', 'block_playerhud');
        }

        $class = new \stdClass();
        $class->blockinstanceid = $this->instanceid;
        $class->name            = \core_text::substr(clean_param($this->scalar_text($aidata['name']), PARAM_TEXT), 0, 100);
        $class->description     = \block_playerhud\utils::sanitize_rich_description(
            $this->scalar_text($aidata['description'] ?? '')
        );
        $class->base_hp         = isset($aidata['hp']) ? max(1, (int)$aidata['hp']) : 100;
        $class->timecreated     = time();
        $class->timemodified    = time();

        $emoji = trim($this->scalar_text($aidata['emoji'] ?? ''));
        if (!empty($emoji) && strpos($emoji, 'http') !== 0) {
            $class->emoji_tier1 = \core_text::substr(clean_param($emoji, PARAM_TEXT), 0, 255);
        }

        $DB->insert_record('block_playerhud_classes', $class);

        return [
            'success'    => true,
            'class_name' => $class->name,
            'provider'   => $result['provider'],
        ];
    }

    /**
     * Generates a story chapter with nodes and choices via AI and saves everything in a transaction.
     *
     * @param string $theme The story theme or setting.
     * @param array $options Optional mechanics constraints: karma_gain, karma_loss, item_id, item_qty.
     * @return array Result array with 'success', 'chapter_title', 'provider', 'chapter_id',
     *     'node_ids' (int[]) and 'choice_ids' (int[]).
     * @throws \moodle_exception If parsing fails or key loading fails.
     */
    public function generate_story(string $theme, array $options = []): array {
        global $DB;

        $prompt = $this->build_prompt_story($theme, $options);
        $result = $this->call_with_fallback($prompt, 'story');

        // Backtick markdown cleanup.
        $cleanjson = preg_replace('/^\x60{3}json|\x60{3}$/m', '', $result['data']);
        $aidata = json_decode($cleanjson, true);

        if (
            !is_array($aidata)
            || !isset($aidata['title']) || !is_string($aidata['title']) || trim($aidata['title']) === ''
            || empty($aidata['nodes']) || !is_array($aidata['nodes'])
        ) {
            throw new \moodle_exception('ai_error_parsing', 'block_playerhud');
        }

        // Keep only scenes with text; a scene without it would be an empty page for students.
        $scenes = array_values(array_filter(
            $aidata['nodes'],
            fn($scene) => is_array($scene) && trim($this->scalar_text($scene['content'] ?? '')) !== ''
        ));
        if (empty($scenes)) {
            throw new \moodle_exception('ai_error_parsing', 'block_playerhud');
        }

        // A chapter without a start scene never shows up for students, and two start scenes are
        // ambiguous: exactly one scene keeps the flag, the first flagged one or else the first scene.
        $startfound = false;
        foreach ($scenes as $i => $scene) {
            $isstart = !empty($scene['is_start']) && !$startfound;
            $startfound = $startfound || $isstart;
            $scenes[$i]['is_start'] = $isstart;
        }
        if (!$startfound) {
            $scenes[0]['is_start'] = true;
        }

        if (!$this->is_story_playable($scenes)) {
            throw new \moodle_exception('ai_error_story_broken', 'block_playerhud');
        }

        $transaction = $DB->start_delegated_transaction();
        $now = time();

        $chapter = new \stdClass();
        $chapter->blockinstanceid = $this->instanceid;
        $title                    = $this->without_chapter_number(clean_param($aidata['title'], PARAM_TEXT));
        $chapter->title           = \core_text::substr($title, 0, 255);
        $chapter->intro_text      = clean_param($this->scalar_text($aidata['intro'] ?? ''), PARAM_TEXT);
        $chapter->unlock_date     = 0;
        $chapter->required_level  = 0;
        $chapter->sortorder       = $DB->count_records(
            'block_playerhud_chapters',
            ['blockinstanceid' => $this->instanceid]
        ) + 1;
        $chapter->timecreated     = $now;
        $chapter->timemodified    = $now;

        $chapterid = $DB->insert_record('block_playerhud_chapters', $chapter);

        // First pass: insert all nodes and build index → real ID map.
        $idxmap = [];
        foreach ($scenes as $nodedata) {
            $node           = new \stdClass();
            $node->chapterid = $chapterid;
            // The content field mirrors scenes::handle_edit_form()'s own treatment of the same
            // field (controller/scenes.php), which keeps rich formatting rather than stripping
            // to plain text — the AI-authored path must not be more restrictive than the manual one.
            $node->content  = \block_playerhud\utils::sanitize_rich_description($this->scalar_text($nodedata['content']));
            $node->is_start = !empty($nodedata['is_start']) ? 1 : 0;
            $node->timecreated  = $now;
            $node->timemodified = $now;
            $nid = $DB->insert_record('block_playerhud_story_nodes', $node);
            $idxmap[(int)($nodedata['index'] ?? count($idxmap))] = $nid;
        }

        // Second pass: insert choices with resolved next_nodeid.
        $choiceids = [];
        foreach ($scenes as $nodedata) {
            if (empty($nodedata['choices']) || !is_array($nodedata['choices'])) {
                continue;
            }

            $nodeid = $idxmap[(int)($nodedata['index'] ?? -1)] ?? 0;
            if (!$nodeid) {
                continue;
            }

            foreach ($nodedata['choices'] as $choicedata) {
                if (!is_array($choicedata) || trim($this->scalar_text($choicedata['text'] ?? '')) === '') {
                    continue;
                }
                $nextnodeid = $idxmap[(int)($choicedata['target_index'] ?? -1)] ?? 0;
                if ($nextnodeid === 0) {
                    // Target_index out of range - skip to avoid false chapter completion.
                    continue;
                }
                $choiceitemqty        = max(0, (int)($choicedata['cost_item_qty'] ?? 0));
                $choiceitemid         = (int)($options['item_id'] ?? 0);
                $choice               = new \stdClass();
                $choice->nodeid       = $nodeid;
                // The answer is untrusted and the column holds 255 characters: a longer choice would make
                // the insert throw and roll the whole generated chapter back.
                $choice->text         = \core_text::substr(
                    clean_param($this->scalar_text($choicedata['text']), PARAM_TEXT),
                    0,
                    255
                );
                $choice->next_nodeid  = $nextnodeid;
                $choice->req_class_id = 0;
                $choice->req_karma_min = 0;
                $choice->karma_delta  = \block_playerhud\game::clamp_karma((int)($choicedata['karma_delta'] ?? 0));
                $choice->set_class_id = 0;
                $choice->cost_itemid  = ($choiceitemid > 0 && $choiceitemqty > 0) ? $choiceitemid : 0;
                $choice->cost_item_qty = ($choiceitemid > 0 && $choiceitemqty > 0) ? $choiceitemqty : 1;
                $choice->timecreated  = $now;
                $choice->timemodified = $now;
                $choiceids[] = (int) $DB->insert_record('block_playerhud_choices', $choice);
            }
        }

        $transaction->allow_commit();

        return [
            'success'       => true,
            'chapter_title' => $chapter->title,
            'provider'      => $result['provider'],
            'chapter_id'    => (int) $chapterid,
            'node_ids'      => array_values($idxmap),
            'choice_ids'    => $choiceids,
        ];
    }

    /**
     * Resolves a host name to every A and AAAA address it currently has.
     *
     * @param string $host The host name.
     * @return string[] Addresses; empty when the name does not resolve.
     */
    protected function resolve_host_ips(string $host): array {
        $ips = [];
        foreach ([DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $field) {
            $records = dns_get_record($host, $type);
            foreach (is_array($records) ? $records : [] as $record) {
                if (!empty($record[$field])) {
                    $ips[] = $record[$field];
                }
            }
        }

        return $ips;
    }

    /**
     * Tells whether an address is on the public internet.
     *
     * @param string $ip A valid IPv4 or IPv6 address.
     * @return bool False for private, reserved and special-purpose addresses.
     */
    private function is_public_ip(string $ip): bool {
        $ispublic = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );

        return $ispublic !== false && !$this->is_special_purpose_ip($ip);
    }

    /**
     * Builds the CURLOPT_RESOLVE entry that pins a host to the public addresses it has right now.
     *
     * is_safe_url() resolves the name once to judge it, and curl would resolve it again to
     * connect: a name that answers with a public address first and an internal one second would
     * pass the check and still be contacted at the internal address. Handing curl the addresses
     * that were just judged removes the second resolution.
     *
     * @param string $url The request URL.
     * @return array|null The CURLOPT_RESOLVE entries; an empty array when the host resolves only to
     *                    non-public addresses (the request must not go out); null when there is
     *                    nothing to pin because the URL already holds an IP address.
     */
    protected function pinned_resolve_entries(string $url): ?array {
        $parts = parse_url($url);
        $host = trim($parts['host'] ?? '', '[]');
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return null;
        }

        $public = array_values(array_filter($this->resolve_host_ips($host), fn(string $ip): bool => $this->is_public_ip($ip)));
        if (!$public) {
            return [];
        }
        $port = (int) ($parts['port'] ?? 443);

        return [$host . ':' . $port . ':' . implode(',', $public)];
    }

    /**
     * Tells whether an IP address belongs to a range that is not the public internet but that
     * FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE does not always cover, depending on
     * the PHP version: carrier-grade NAT, benchmarking and documentation networks, the deprecated
     * site-local IPv6 range, and IPv6 addresses that embed an IPv4 one (IPv4-compatible ::/96,
     * IPv4-mapped, NAT64 and 6to4). PHP lets ::7f00:1 (::127.0.0.1) and ::a9fe:a9fe
     * (::169.254.169.254) through, and a host whose AAAA record answers one of them would otherwise
     * be pinned and contacted at the internal address.
     *
     * @param string $ip A valid IPv4 or IPv6 address.
     * @return bool True when the address is in one of those ranges.
     */
    private function is_special_purpose_ip(string $ip): bool {
        $ranges = [
            '100.64.0.0/10',
            '192.0.0.0/24',
            '192.0.2.0/24',
            '198.18.0.0/15',
            '198.51.100.0/24',
            '203.0.113.0/24',
            '::/96',
            '::ffff:0:0/96',
            '64:ff9b::/96',
            '2002::/16',
            'fec0::/10',
        ];

        return address_in_subnet($ip, implode(',', $ranges));
    }

    /**
     * Returns a value from the AI's JSON as a string, or an empty string when it is not a scalar.
     *
     * The answer is untrusted: an array or object where text was expected must not reach a
     * string cast, which would only raise a notice and produce the word "Array".
     *
     * @param mixed $value The decoded JSON value.
     * @return string The value as a string, or '' for arrays, objects and null.
     */
    private function scalar_text(mixed $value): string {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Seconds a single provider request may take. A method rather than the bare constant so a test can shorten it.
     *
     * @return int
     */
    protected function http_timeout(): int {
        return static::HTTP_TIMEOUT;
    }

    /**
     * Executes a HTTP request using Moodle's curl class and times it.
     *
     * @param string $url The target URL.
     * @param string $payload The POST data.
     * @param array $headers Request headers.
     * @param string $source The source identifier.
     * @return array Result array with success status, data, provider and seconds — provider is set
     *               on both outcomes, so a caller can attribute a failed attempt, and seconds says how
     *               long the provider took to answer or to give up.
     */
    protected function curl_request(string $url, string $payload, array $headers, string $source): array {
        $started = microtime(true);
        $result = $this->send_request($url, $payload, $headers, $source);
        $result['seconds'] = round(microtime(true) - $started, 1);

        return $result;
    }

    /**
     * Sends the request to the provider and turns the answer into a result array.
     *
     * @param string $url The target URL.
     * @param string $payload The POST data.
     * @param array $headers Request headers.
     * @param string $source The source identifier.
     * @return array Result array with success status, data and provider.
     */
    private function send_request(string $url, string $payload, array $headers, string $source): array {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        // Moodle core curl class handles Proxy and SSL settings automatically.
        $curl = new \curl();

        // Sets the headers using the Moodle API (array).
        $curl->setHeader($headers);

        // Moodle's curl class turns peer verification off by default, but this request carries the
        // provider API key in its headers: a certificate that is not verified would let anyone on
        // the network path read it. Both options are set explicitly.
        $options = [
            'timeout' => $this->http_timeout(),
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            // The providers answer directly: a redirect would only move the request, and the key
            // with it, to a host that is_safe_url() never looked at.
            'CURLOPT_FOLLOWLOCATION' => false,
        ];

        $pinned = $this->pinned_resolve_entries($url);
        if ($pinned === []) {
            return [
                'success' => false,
                'message' => get_string('error_connection', 'block_playerhud'),
                'provider' => $source,
            ];
        }
        if ($pinned !== null) {
            $options['CURLOPT_RESOLVE'] = $pinned;
        }

        // Executes the POST request.
        // The post() method returns the response body directly.
        $response = $curl->post($url, $payload, $options);

        // Get HTTP status code and errors from the object properties.
        $info = $curl->get_info();
        $code = isset($info['http_code']) ? (int)$info['http_code'] : 0;
        $curlerror = $curl->get_errno();

        // 1. Check for cURL level errors (e.g., DNS, Timeout).
        if ($curlerror) {
            // 1.1 $curl->error contains the error message.
            $msg = get_string('error_connection', 'block_playerhud') . ' (' . $curl->error . ')';
            return ['success' => false, 'message' => $msg, 'provider' => $source];
        }

        // 2. Check for HTTP level errors (e.g., 401, 500).
        if ($code !== 200) {
            // Tries to extract error message from JSON response body if available.
            $errormsg = '';
            if (!empty($response)) {
                $decodederror = json_decode($response, true);
                if (isset($decodederror['error']['message'])) {
                    // The remote provider's error text is untrusted input: it reaches the
                    // teacher's Notification.alert() modal, which renders its body as HTML.
                    $errormsg = ': ' . clean_param($decodederror['error']['message'], PARAM_TEXT);
                }
            }

            $msg = get_string(
                'error_service_code',
                'block_playerhud',
                ['service' => $source, 'code' => $code . $errormsg]
            );
            $failure = ['success' => false, 'message' => $msg, 'provider' => $source];
            if ($code === 429) {
                $failure['retryafter'] = $this->retry_after_seconds((array) $curl->getResponse());
            }
            return $failure;
        }

        // 3. Process Success.
        return $this->answer_from_response((string) $response, $source);
    }

    /**
     * Reads the Retry-After response header, in whole seconds rounded up.
     *
     * @param array $headers Response headers by name, as the curl class returns them.
     * @return int Seconds to wait, or 0 when the header is absent or is not a number.
     */
    private function retry_after_seconds(array $headers): int {
        foreach ($headers as $name => $value) {
            if (strcasecmp(trim((string) $name), 'retry-after') !== 0) {
                continue;
            }
            $value = trim((string) (is_array($value) ? end($value) : $value));
            return is_numeric($value) ? (int) ceil((float) $value) : 0;
        }

        return 0;
    }

    /**
     * Turns the body of a successful HTTP response into the provider answer.
     *
     * @param string $response The raw response body.
     * @param string $source The provider name ('Gemini' or the OpenAI-compatible label).
     * @return array The answer: success with the text, or a failure that names the reason.
     */
    protected function answer_from_response(string $response, string $source): array {
        $decoded = json_decode($response, true);
        $content = '';

        if ($source === 'Gemini') {
            $content = $decoded['candidates'][0]['content']['parts'][0]['text'] ?? '';
        } else {
            $content = $decoded['choices'][0]['message']['content'] ?? '';
        }

        // An answer with no text (a blocked prompt, an interrupted generation, a gateway's error page)
        // is a failure that names the reason, so the next provider is tried instead of the chain
        // stopping on an empty success.
        if (trim((string) $content) === '') {
            $reason = $source === 'Gemini'
                ? ($decoded['promptFeedback']['blockReason'] ?? ($decoded['candidates'][0]['finishReason'] ?? ''))
                : ($decoded['choices'][0]['finish_reason'] ?? ($decoded['error']['message'] ?? ''));
            $reason = is_scalar($reason) ? clean_param((string) $reason, PARAM_TEXT) : '';
            return [
                'success' => false,
                'message' => get_string('ai_error_empty_answer', 'block_playerhud', $source)
                    . ($reason !== '' ? ' (' . $reason . ')' : ''),
                'provider' => $source,
            ];
        }

        // An answer that stopped at the output limit is incomplete even when it still reads as JSON (a story would be
        // saved with half of its scenes), so it fails and the next provider is tried.
        $stop = $source === 'Gemini'
            ? ($decoded['candidates'][0]['finishReason'] ?? '')
            : ($decoded['choices'][0]['finish_reason'] ?? '');
        if ($stop === 'MAX_TOKENS' || $stop === 'length') {
            return [
                'success' => false,
                'message' => get_string('ai_error_truncated', 'block_playerhud', $source),
                'provider' => $source,
            ];
        }

        return ['success' => true, 'data' => $content, 'provider' => $source];
    }
}
