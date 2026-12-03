<?php

namespace Tests\Unit;

/**
 * Tests for stripping [html] and [html_snippet] BBCode in visitor inputs,
 * offline request saving, incoming webhooks, and BBCode callbacks.
 *
 * Migrated from the standalone lhc_web/tests/OfflineRequestHtmlBBCodeTest.php
 * suite to PHPUnit. The legacy classes under test are loaded by LegacyTestCase.
 */
class OfflineRequestHtmlBBCodeTest extends LegacyTestCase
{
    /** @var array<\erLhcoreClassModelChat> */
    private array $createdChats = [];

    /** @var bool */
    private bool $hadOfflineConfigCache = false;

    /** @var mixed */
    private $previousOfflineConfigCache = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$legacyBasePath) {
            chdir(self::$legacyBasePath);

            $sys = \erLhcoreClassSystem::instance();
            if (empty($sys->SiteDir) || !is_dir($sys->SiteDir . 'translations')) {
                $sys->SiteDir = self::$legacyBasePath . '/';
            }
            if (empty($sys->Language)) {
                $sys->Language = 'en_EN';
            }
        }

        $this->createdChats = [];

        $cacheKey = 'lhc_erLhcoreClassModelChatConfigoffline_settings';
        $this->hadOfflineConfigCache = array_key_exists($cacheKey, $GLOBALS);
        $this->previousOfflineConfigCache = $this->hadOfflineConfigCache ? $GLOBALS[$cacheKey] : null;

        $offlineConfig = new \erLhcoreClassModelChatConfig();
        $offlineConfig->identifier = 'offline_settings';
        $offlineConfig->value = serialize([]);
        $GLOBALS[$cacheKey] = $offlineConfig;
    }

    protected function tearDown(): void
    {
        foreach ($this->createdChats as $chat) {
            if (!empty($chat->id)) {
                $messages = \erLhcoreClassModelmsg::getList([
                    'filter' => ['chat_id' => $chat->id],
                    'limit' => false,
                ]);
                foreach ($messages as $message) {
                    $message->removeThis();
                }
                $chat->removeThis();
            }
        }
        $this->createdChats = [];

        $cacheKey = 'lhc_erLhcoreClassModelChatConfigoffline_settings';
        if ($this->hadOfflineConfigCache) {
            $GLOBALS[$cacheKey] = $this->previousOfflineConfigCache;
        } else {
            unset($GLOBALS[$cacheKey]);
        }

        parent::tearDown();
    }

    /**
     * Fetch messages saved for a chat in insertion order.
     *
     * @return array<\erLhcoreClassModelmsg>
     */
    private function getChatMessages(int $chatId): array
    {
        return array_values(\erLhcoreClassModelmsg::getList([
            'filter' => ['chat_id' => $chatId],
            'sort' => 'id ASC',
            'limit' => false,
        ]));
    }

    // -----------------------------------------------------------------------
    // 1. Unit tests for erLhcoreClassChatValidator::stripHtmlBBCode()
    // -----------------------------------------------------------------------
    public function test_strip_html_bbcode()
    {
        $cases = [
            ['Plain text message', 'Plain text message', 'leaves plain text untouched'],
            ['[b]Bold[/b] and [i]italic[/i]', '[b]Bold[/b] and [i]italic[/i]', 'preserves safe BBCode tags'],
            ['', '', 'empty string stays empty'],
            ['Hello [html]<script>alert(1)</script>[/html] world', 'Hello  world', 'strips [html]...[/html] block'],
            ['[html]<img src=x onerror=alert(1)>[/html]', '', 'strips entire [html] payload'],
            ["Before\n[HTML]<svg\nonload=alert(1)>[/HTML]\nAfter", "Before\n\nAfter", 'strips case-insensitive multiline [HTML] block'],
            ['Test [html_snippet]12[/html_snippet] end', 'Test  end', 'strips [html_snippet]...[/html_snippet] block'],
            ['Test [HTML_SNIPPET]12[/HTML_SNIPPET] end', 'Test  end', 'strips uppercase [HTML_SNIPPET] block'],
            ['[ht[html][/html]ml]<img src=x onerror=alert(1)>[/ht[html][/html]ml]', '', 'strips nested obfuscated [html] block'],
            ['[ht[html]ml]<img src=x onerror=alert(1)>[/ht[/html]ml]', '', 'strips nested single-tag obfuscation'],
            ["[html][html]<img src=x onerror=document.head.appendChild(Object.assign(document.createElement('script'),{src:'//example.com/sript.js'}))>[/html][/html]", '', 'strips double-wrapped [html][html]...[/html][/html] payload'],
            ['[html]<img src=x onerror=alert(1)>', '<img src=x onerror=alert(1)>', 'strips unclosed opening [html] tag'],
            ['hello [/html] world', 'hello  world', 'strips stray closing [/html] tag'],
            ['hello [html_snippet] world [/html_snippet]', 'hello ', 'strips [html_snippet] pair even with text inside'],
            ['hello [html_snippet] world', 'hello  world', 'strips unclosed [html_snippet] tag'],
            [null, null, 'returns null unchanged'],
            [123, 123, 'returns int unchanged'],
        ];

        foreach ($cases as [$input, $expected, $label]) {
            $this->assertSame($expected, \erLhcoreClassChatValidator::stripHtmlBBCode($input), $label);
        }
    }

    // -----------------------------------------------------------------------
    // 2. Integration-style tests for erLhcoreClassChatValidator::saveOfflineRequest()
    // -----------------------------------------------------------------------
    public function test_save_offline_request_strips_html_bbcode_from_fields_and_question()
    {
        $chat = new \erLhcoreClassModelChat();
        $chat->nick = 'Alice [html]<script>alert("nick")</script>[/html]';
        $chat->phone = '12345 [html]<img src=x onerror=alert("phone")>[/html]';
        $chat->email = 'alice@example.com';
        $chat->additional_data = 'Note: [html_snippet]99[/html_snippet] [html]<b>raw</b>[/html]';
        $inputData = (object)['email' => 'alice@example.com', 'has_file' => false];

        $saved = \erLhcoreClassChatValidator::saveOfflineRequest([
            'chat' => $chat,
            'input_data' => $inputData,
            'question' => 'Need help [html]<img src=x onerror=alert(1)>[/html] please [html_snippet]1[/html_snippet]',
        ]);
        $this->createdChats[] = $chat;

        $this->assertTrue($saved, 'saveOfflineRequest returns true');

        $savedMessages = $this->getChatMessages((int)$chat->id);
        $this->assertSame(2, count($savedMessages), 'saves offline body message and status notice');

        $bodyMsg = $savedMessages[0]->msg;
        $this->assertFalse(stripos($bodyMsg, '[html]') !== false, 'saved offline message contains no [html] tag');
        $this->assertFalse(stripos($bodyMsg, '[/html]') !== false, 'saved offline message contains no [/html] tag');
        $this->assertFalse(stripos($bodyMsg, '[html_snippet]') !== false, 'saved offline message contains no [html_snippet] tag');
        $this->assertFalse(strpos($bodyMsg, 'onerror=alert') !== false, 'saved offline message strips injected HTML payload');
        $this->assertTrue(strpos($bodyMsg, '[b]Visitor query[/b]:') !== false, 'preserves default [b] BBCode formatting');
        $this->assertTrue(strpos($bodyMsg, 'Need help  please') !== false, 'preserves legitimate visitor question text');
    }

    public function test_save_offline_request_strips_split_tags_across_fields()
    {
        $chat = new \erLhcoreClassModelChat();
        $chat->nick = '[/html] Bob';
        $chat->phone = '555';
        $chat->email = 'bob@example.com';
        $inputData = (object)['email' => 'bob@example.com', 'has_file' => false];

        \erLhcoreClassChatValidator::saveOfflineRequest([
            'chat' => $chat,
            'input_data' => $inputData,
            'question' => 'Hello [html]<img src=x onerror=alert(1)>',
        ]);
        $this->createdChats[] = $chat;

        $savedMessages = $this->getChatMessages((int)$chat->id);
        $this->assertSame(2, count($savedMessages), 'split-tag offline request saves message');

        $bodyMsg = $savedMessages[0]->msg;
        $this->assertFalse(stripos($bodyMsg, '[html]') !== false, 'split-tag attack leaves no [html] tag');
        $this->assertFalse(stripos($bodyMsg, '[/html]') !== false, 'split-tag attack leaves no [/html] tag');
    }

    public function test_save_offline_request_strips_nested_obfuscated_tag()
    {
        $chat = new \erLhcoreClassModelChat();
        $chat->nick = 'Charlie';
        $inputData = (object)['email' => 'charlie@example.com', 'has_file' => false];

        \erLhcoreClassChatValidator::saveOfflineRequest([
            'chat' => $chat,
            'input_data' => $inputData,
            'question' => 'Hi [ht[html][/html]ml]<img src=x onerror=alert(1)>[/ht[html][/html]ml] there',
        ]);
        $this->createdChats[] = $chat;

        $savedMessages = $this->getChatMessages((int)$chat->id);
        $this->assertSame(2, count($savedMessages), 'nested obfuscated tag offline request saves message');

        $bodyMsg = $savedMessages[0]->msg;
        $this->assertFalse(stripos($bodyMsg, '[html]') !== false, 'nested obfuscated tag leaves no [html]');
        $this->assertFalse(strpos($bodyMsg, 'onerror=alert(1)') !== false, 'nested obfuscated payload is removed');
        $this->assertTrue(strpos($bodyMsg, 'Hi  there') !== false, 'surrounding text is preserved');
    }

    public function test_save_offline_request_with_only_html_question_saves_no_messages()
    {
        $chat = new \erLhcoreClassModelChat();
        $chat->nick = 'Dave';
        $inputData = (object)['email' => 'dave@example.com', 'has_file' => false];

        \erLhcoreClassChatValidator::saveOfflineRequest([
            'chat' => $chat,
            'input_data' => $inputData,
            'question' => '   [html]<script>alert(1)</script>[/html]   ',
        ]);
        $this->createdChats[] = $chat;

        $savedMessages = $this->getChatMessages((int)$chat->id);
        $this->assertSame(0, count($savedMessages), 'question containing only [html] block saves no message');
    }

    // -----------------------------------------------------------------------
    // 3. hasHtmlBBCode() and webhook stripHtmlBBCode()
    // -----------------------------------------------------------------------
    public function test_has_html_bbcode_and_webhook_strip_html_bbcode()
    {
        $this->assertTrue(\erLhcoreClassChatValidator::hasHtmlBBCode('[html]<b>x</b>[/html]'), 'detects [html]');
        $this->assertTrue(\erLhcoreClassChatValidator::hasHtmlBBCode('[HTML]x[/HTML]'), 'detects uppercase [HTML]');
        $this->assertTrue(\erLhcoreClassChatValidator::hasHtmlBBCode('hello [html_snippet]5[/html_snippet]'), 'detects [html_snippet]');
        $this->assertTrue(\erLhcoreClassChatValidator::hasHtmlBBCode('stray [/HTML_SNIPPET]'), 'detects stray closing [/HTML_SNIPPET]');
        $this->assertFalse(\erLhcoreClassChatValidator::hasHtmlBBCode('[b]bold[/b] html plain text'), 'does not flag plain text containing word html');
        $this->assertFalse(\erLhcoreClassChatValidator::hasHtmlBBCode(''), 'does not flag empty string');

        $webhookSanitized = \erLhcoreClassChatWebhookIncoming::stripHtmlBBCode([
            'text' => 'Hi [ht[html]ml]<img src=x onerror=alert(1)>[/ht[/html]ml]!',
            'count' => 7,
        ]);
        $this->assertSame('Hi <img src=x onerror=alert(1)>!', $webhookSanitized['text'], 'webhook stripHtmlBBCode removes nested obfuscated [html] wrapper tags');
        $this->assertSame(7, $webhookSanitized['count'], 'webhook stripHtmlBBCode leaves non-string values intact');
    }

    // -----------------------------------------------------------------------
    // 4. erLhcoreClassBBCode callbacks (_make_button_action, _make_url_embed_image)
    // -----------------------------------------------------------------------
    public function test_bbcode_callbacks()
    {
        $btnHtml = \erLhcoreClassBBCode::_make_button_action([
            '[button_action=x\');alert(1);//]Click[/button_action]',
            "x');alert(1);//",
            'Click',
        ]);
        $this->assertTrue(
            strpos($btnHtml, "lhinst.buttonAction(\$(this),'x\\&#039;);alert(1);//')") !== false,
            '_make_button_action escapes single quote inside onclick JS string'
        );

        $btnBackslash = \erLhcoreClassBBCode::_make_button_action([
            '[button_action=x\\\');alert(1);//]Click[/button_action]',
            "x\\');alert(1);//",
            'Click',
        ]);
        $this->assertTrue(
            strpos($btnBackslash, "lhinst.buttonAction(\$(this),'x\\\\\\&#039;);alert(1);//')") !== false,
            '_make_button_action escapes backslash before single quote'
        );

        $imgJs = \erLhcoreClassBBCode::make_clickable(htmlspecialchars('[img=javascript:alert(1)]https://example.com/a.png[/img]'), ['sender' => 0]);
        $this->assertFalse(stripos($imgJs, 'javascript:') !== false, '_make_url_embed_image rejects javascript: href');

        $imgRel = \erLhcoreClassBBCode::make_clickable(htmlspecialchars('[img=example.com/page]https://example.com/a.png[/img]'), ['sender' => 0]);
        $this->assertTrue(strpos($imgRel, 'href="https://example.com/page"') !== false, '_make_url_embed_image emits esc_url() sanitized href');

        $nestedVisitor = \erLhcoreClassBBCode::make_clickable(htmlspecialchars('Hi [ht[html][/html]ml]<img src=x onerror=alert(1)>[/ht[html][/html]ml]'), ['sender' => 0]);
        $this->assertFalse(strpos($nestedVisitor, '<img') !== false, 'make_clickable strips nested [html] for visitor messages');
        $this->assertSame('Hi', trim($nestedVisitor), 'make_clickable preserves surrounding text for visitor messages');

        $doubleWrappedPayload = "[html][html]<img src=x onerror=document.head.appendChild(Object.assign(document.createElement('script'),{src:'//example.com/sript.js'}))>[/html][/html]";
        $doubleWrappedVisitor = \erLhcoreClassBBCode::make_clickable(htmlspecialchars($doubleWrappedPayload), ['sender' => 0]);
        $this->assertFalse(strpos($doubleWrappedVisitor, '<img') !== false, 'make_clickable strips double-wrapped [html][html] payload for visitor messages');
        $this->assertFalse(stripos($doubleWrappedVisitor, '[html]') !== false, 'make_clickable leaves no [html] tag for double-wrapped payload');
        $this->assertSame('', trim($doubleWrappedVisitor), 'make_clickable returns empty string for double-wrapped [html][html] payload');
    }
}
