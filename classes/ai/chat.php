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

use block_playerhud\local\ai_policy;

/**
 * Multi-turn AI chat for the Game Master Assistant tab.
 *
 * Extends generator to reuse key loading, SSRF protection, and provider fallback.
 * Accepts a full conversation history and returns a structured reply that may
 * include an optional action card for the teacher to confirm.
 *
 * @package    block_playerhud
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class chat extends generator {
    /**
     * Sends a multi-turn conversation to the configured AI provider.
     *
     * The last element of $messages must be the current user turn. The configured
     * key level (personal or site) is used first with native multi-turn support
     * (Gemini → Groq → OpenAI-compatible); core_ai is tried only when no key is
     * configured at any level.
     *
     * @param string $systemprompt System instruction describing the AI role and context.
     * @param array $messages Conversation history as [{role, content}, ...].
     *              Roles must be 'user' or 'assistant'.
     * @return array {reply: string, action: array|null, provider: string}
     * @throws \moodle_exception If the AI tools are turned off in the course, no key is available or all
     *         providers fail.
     */
    public function send(string $systemprompt, array $messages): array {
        global $USER;

        $this->require_enabled_in_context();

        [$geminikey, $groqkey, $openaikey, $openaiurl, $openaimodel, $keysource] = $this->load_api_keys();

        $nokeys = empty($geminikey) && empty($groqkey) && empty($openaikey);
        if (!$nokeys || $this->has_core_ai_provider()) {
            ai_policy::require_agreed((int) $USER->id);
            $this->release_session();
        }
        $result = ['success' => false, 'message' => ''];
        $attempts = [];

        // Configured key level first, with native multi-turn support.
        if (!empty($geminikey)) {
            $result = $this->call_gemini_chat($systemprompt, $messages, $geminikey);
            $attempts[] = $result;
        }

        if (!$result['success'] && !empty($groqkey)) {
            $result = $this->call_groq_chat($systemprompt, $messages, $groqkey);
            array_push($attempts, ...($result['earlier'] ?? []));
            $attempts[] = $result;
        }

        if (!$result['success'] && !empty($openaikey) && !empty($openaiurl)) {
            $result = $this->call_openai_chat(
                $systemprompt,
                $messages,
                $openaikey,
                $openaiurl,
                $openaimodel
            );
            $attempts[] = $result;
        }

        // See generator::report_hub_attempts() — reports every attempt made with a
        // hub-borrowed key, so the hub's usage report reflects requests it never saw
        // directly, including ones that failed.
        $this->report_hub_attempts($attempts, $keysource, 'chat');
        $this->log_failed_attempts($attempts, $keysource, 'chat');

        // Bottom of the ladder: Moodle core_ai, only when no key is configured.
        // core_ai has no native multi-turn API, so the history is flattened.
        if (!$result['success'] && $nokeys && $this->has_core_ai_provider()) {
            $chatlines = [];
            foreach ($messages as $msg) {
                $role = $msg['role'] === 'assistant' ? 'Assistant' : 'User';
                $chatlines[] = $role . ': ' . $msg['content'];
            }
            $parts = ['system' => $systemprompt, 'user' => implode("\n", $chatlines)];
            $result = $this->call_core_ai($parts);
        }

        if (!$result['success']) {
            if ($nokeys && empty($result['message'])) {
                throw new \moodle_exception('ai_error_no_keys', 'block_playerhud');
            }
            $errmsg = !empty($result['message'])
                ? $result['message']
                : get_string('ai_error_no_keys', 'block_playerhud');
            throw new \moodle_exception('ai_error_offline', 'block_playerhud', '', $errmsg);
        }

        $parsed = $this->parse_chat_response($result['data'], $result['provider']);
        $parsed['action'] = $this->label_action($parsed['action']);
        $this->log_chat($result['provider'], $messages);
        return $parsed;
    }

    /**
     * Names of the management tabs the open_tab action may open, keyed by tab.
     *
     * @return array Tab label keyed by tab name.
     */
    public static function tab_labels(): array {
        return [
            'items'    => get_string('tab_items', 'block_playerhud'),
            'quests'   => get_string('tab_quests', 'block_playerhud'),
            'classes'  => get_string('tab_classes', 'block_playerhud'),
            'chapters' => get_string('tab_chapters', 'block_playerhud'),
            'reports'  => get_string('tab_reports', 'block_playerhud'),
            'config'   => get_string('tab_config', 'block_playerhud'),
        ];
    }

    /**
     * Reads a name the AI suggested in an action, as the card shows it and as the action saves it.
     *
     * @param array $params Action parameters, written by the AI.
     * @param string $key Parameter name.
     * @return string Empty when it is missing or is not text.
     */
    public static function suggested_name(array $params, string $key): string {
        $value = (isset($params[$key]) && is_scalar($params[$key])) ? (string) $params[$key] : '';
        return \core_text::substr(trim(clean_param($value, PARAM_TEXT)), 0, 255);
    }

    /**
     * Reads what the choices of a proposed chapter cost, shared by the card and by the action.
     *
     * @param int $instanceid Block instance ID.
     * @param array $params Action parameters, written by the AI.
     * @return \stdClass|null The id and name of the item and the total qty; null when the choices are free, which
     *     includes an item that is disabled or belongs to another block.
     */
    public static function chapter_cost(int $instanceid, array $params): ?\stdClass {
        global $DB;

        $number = static fn(string $key): int => is_scalar($params[$key] ?? null) ? (int) $params[$key] : 0;
        if ($number('item_qty') <= 0 || $number('item_id') <= 0) {
            return null;
        }
        $item = $DB->get_record('block_playerhud_items', [
            'id' => $number('item_id'),
            'blockinstanceid' => $instanceid,
            'enabled' => 1,
        ], 'id, name');

        return $item ? (object) [
            'id' => (int) $item->id,
            'name' => \block_playerhud\utils::plain_string($item->name),
            'qty' => $number('item_qty'),
        ] : null;
    }

    /**
     * Writes the label of the confirmation card from the action itself, in the interface language.
     *
     * A label written by the AI copied the English wording of the prompt's examples, so the card read
     * "Create quest: ..." in a Portuguese course. Only the name the AI suggests is kept. An action of an
     * unknown type keeps its label: the server refuses to run it anyway.
     *
     * @param array|null $action Action decoded from the AI reply.
     * @return array|null The same action with its label replaced.
     */
    protected function label_action(?array $action): ?array {
        if ($action === null || !isset($action['type']) || !is_string($action['type'])) {
            return $action;
        }
        $params = (isset($action['params']) && is_array($action['params'])) ? $action['params'] : [];
        $text = static fn(string $key): string => self::suggested_name($params, $key);

        switch ($action['type']) {
            case 'create_item':
                $name = $text('name') !== '' ? $text('name') : $text('theme');
                $label = get_string('assistant_label_create_item', 'block_playerhud', (object) [
                    'name' => $name,
                    'xp' => max(1, (int) ($params['xp'] ?? 10)),
                ]);
                break;
            case 'create_quest':
                $label = get_string('assistant_label_create_quest', 'block_playerhud', $text('name'));
                break;
            case 'create_chapter':
                $title = self::without_chapter_number($text('title') !== '' ? $text('title') : $text('theme'));
                $cost = self::chapter_cost($this->instanceid, $params);
                $label = $cost === null
                    ? get_string('assistant_label_create_chapter', 'block_playerhud', $title)
                    : get_string('assistant_label_create_chapter_cost', 'block_playerhud', (object) [
                        'title' => $title,
                        'qty' => $cost->qty,
                        'item' => $cost->name,
                    ]);
                break;
            case 'open_tab':
                $tabs = self::tab_labels();
                $tab = $text('tab');
                $label = get_string('assistant_label_open_tab', 'block_playerhud', $tabs[$tab] ?? $tabs['items']);
                break;
            default:
                return $action;
        }
        $action['label'] = $label;
        return $action;
    }

    /**
     * Calls the Gemini API with full conversation history.
     *
     * Gemini uses role 'model' for assistant turns instead of 'assistant'.
     *
     * @param string $systemprompt System instruction text.
     * @param array $messages Conversation history [{role, content}].
     * @param string $key Gemini API key.
     * @return array curl_request result array.
     */
    protected function call_gemini_chat(string $systemprompt, array $messages, string $key): array {
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-flash-latest:generateContent';

        $contents = [];
        foreach ($messages as $msg) {
            $role = ($msg['role'] === 'assistant') ? 'model' : 'user';
            $contents[] = ['role' => $role, 'parts' => [['text' => $msg['content']]]];
        }

        $data = [
            'systemInstruction' => ['parts' => [['text' => $systemprompt]]],
            'contents' => $contents,
        ];

        return $this->curl_request(
            $url,
            json_encode($data),
            ['Content-Type: application/json', 'x-goog-api-key: ' . $key],
            'Gemini'
        );
    }

    /**
     * Calls the Groq API with full conversation history.
     *
     * @param string $systemprompt System instruction text.
     * @param array $messages Conversation history [{role, content}].
     * @param string $key Groq API key.
     * @return array curl_request result array.
     */
    protected function call_groq_chat(string $systemprompt, array $messages, string $key): array {
        $url = 'https://api.groq.com/openai/v1/chat/completions';

        $msgs = [['role' => 'system', 'content' => $systemprompt]];
        foreach ($messages as $msg) {
            $msgs[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }

        $data = [
            'model' => 'openai/gpt-oss-120b',
            'messages' => $msgs,
            'max_completion_tokens' => self::GROQ_MAX_COMPLETION_TOKENS,
        ];

        return $this->with_rate_limit_wait(fn(): array => $this->curl_request(
            $url,
            json_encode($data),
            ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
            'Groq'
        ));
    }

    /**
     * Calls any OpenAI-compatible endpoint with full conversation history.
     *
     * @param string $systemprompt System instruction text.
     * @param array $messages Conversation history [{role, content}].
     * @param string $key API key.
     * @param string $baseurl Full endpoint URL (e.g. https://api.openai.com/v1/chat/completions).
     * @param string $model Model identifier (e.g. gpt-4o-mini).
     * @return array curl_request result array.
     */
    protected function call_openai_chat(
        string $systemprompt,
        array $messages,
        string $key,
        string $baseurl,
        string $model
    ): array {
        $msgs = [['role' => 'system', 'content' => $systemprompt]];
        foreach ($messages as $msg) {
            $msgs[] = ['role' => $msg['role'], 'content' => $msg['content']];
        }

        $data = [
            'model' => !empty($model) ? $model : self::DEFAULT_OPENAI_MODEL,
            'messages' => $msgs,
        ];

        return $this->curl_request(
            $baseurl,
            json_encode($data),
            ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
            \block_playerhud\utils::PROVIDER_CUSTOM
        );
    }

    /**
     * Parses the raw AI response text into a structured reply + optional action.
     *
     * Expected JSON from AI:
     *   {"reply": "...", "action": {"type": "...", "label": "...", "params": {...}}}
     * or:
     *   {"reply": "..."}
     *
     * Falls back to treating the entire response as a plain-text reply when the
     * AI ignores the JSON format instruction.
     *
     * @param string $raw Raw text returned by the provider.
     * @param string $provider Provider name for the return array.
     * @return array {reply: string, action: array|null, provider: string}
     */
    protected function parse_chat_response(string $raw, string $provider): array {
        // Strip optional markdown fences.
        $cleaned = preg_replace('/^\x60{3}json\s*/im', '', $raw);
        $cleaned = preg_replace('/\x60{3}\s*$/m', '', $cleaned);
        $cleaned = trim($cleaned);

        $decoded = json_decode($cleaned, true);

        // A reply that is a list or an object is not a reply: it falls through to the extraction below
        // instead of showing the word Array in the chat. An explicit null is an empty reply.
        $replyisusable = is_array($decoded) && array_key_exists('reply', $decoded)
            && ($decoded['reply'] === null || is_scalar($decoded['reply']));
        if ($replyisusable) {
            $action = (isset($decoded['action']) && is_array($decoded['action']))
                ? $decoded['action']
                : null;
            return [
                'reply'    => (string) ($decoded['reply'] ?? ''),
                'action'   => $action,
                'provider' => $provider,
            ];
        }

        // Second attempt: string-based extraction for when the model produces invalid JSON
        // (e.g. unescaped double quotes inside the reply value — common with core_ai providers
        // that do not support JSON output mode). Extracts reply and action independently.
        $extracted = $this->extract_reply_and_action($cleaned);
        if ($extracted !== null) {
            return $extracted + ['provider' => $provider];
        }

        // Fallback: plain text reply (AI did not honour the JSON instruction).
        return [
            'reply'    => $raw,
            'action'   => null,
            'provider' => $provider,
        ];
    }

    /**
     * Extracts reply text and action object from a malformed JSON string.
     *
     * Handles the common case where the model places unescaped double quotes
     * inside the reply string value, making the outer object invalid JSON while
     * the action sub-object (which contains no free text) remains valid.
     *
     * @param string $cleaned JSON string with markdown fences already stripped.
     * @return array|null Array with 'reply' and 'action' keys, or null if extraction fails.
     */
    private function extract_reply_and_action(string $cleaned): ?array {
        $replykey  = '"reply":"';
        $actionkey = '","action":';

        $replypos  = strpos($cleaned, $replykey);
        $actionpos = strpos($cleaned, $actionkey);

        // Response has both reply and action fields.
        if ($replypos !== false && $actionpos !== false) {
            $replytext  = substr($cleaned, $replypos + strlen($replykey), $actionpos - $replypos - strlen($replykey));
            $actionjson = trim(substr($cleaned, $actionpos + strlen($actionkey)));
            $action     = $this->extract_json_object($actionjson);
            return ['reply' => $replytext, 'action' => $action];
        }

        // Response has only a reply field (no action).
        if ($replypos !== false) {
            $after     = substr($cleaned, $replypos + strlen($replykey));
            $endpos    = strrpos($after, '"');
            $replytext = $endpos !== false ? substr($after, 0, $endpos) : $after;
            return ['reply' => $replytext, 'action' => null];
        }

        return null;
    }

    /**
     * Extracts the first complete JSON object from a string using brace counting.
     *
     * @param string $str String starting at or before the opening brace.
     * @return array|null Decoded array or null if extraction fails.
     */
    private function extract_json_object(string $str): ?array {
        $start = strpos($str, '{');
        if ($start === false) {
            return null;
        }
        $depth = 0;
        $len   = strlen($str);
        for ($i = $start; $i < $len; $i++) {
            if ($str[$i] === '{') {
                $depth++;
            } else if ($str[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    $decoded = json_decode(substr($str, $start, $i - $start + 1), true);
                    return is_array($decoded) ? $decoded : null;
                }
            }
        }
        return null;
    }

    /**
     * Inserts a row in block_playerhud_ai_logs for each chat exchange.
     *
     * @param string $provider Provider display name.
     * @param array $messages Full conversation history.
     * @return void
     */
    private function log_chat(string $provider, array $messages): void {
        global $DB, $USER;

        // Grab the last user message as the logged "object_name".
        $lastuser = '';
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]['role'] === 'user') {
                $lastuser = $messages[$i]['content'];
                break;
            }
        }

        $record = new \stdClass();
        $record->blockinstanceid = $this->instanceid;
        $record->userid          = (int) $USER->id;
        $record->action_type     = 'chat';
        $record->object_name     = \core_text::substr(clean_param($lastuser, PARAM_TEXT), 0, 255);
        $record->ai_provider     = \core_text::substr($provider, 0, 50);
        $record->timecreated     = time();
        $DB->insert_record('block_playerhud_ai_logs', $record, false);
    }
}
