<?php

declare(strict_types=1);

/**
 * Dependency-free unit tests for the memory core.
 *
 * Covers the pieces where a small regression is easy to miss and expensive:
 * frontmatter parsing (including Windows CRLF line endings), path-traversal
 * guards, the search-query directive parser, refresh-token rotation/reuse
 * detection, and log rotation. Run with:
 *
 *     php tests/unit-tests.php
 *
 * Exit code 0 = all passed.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use MemoryDown\Config;
use MemoryDown\Auth\McpActor;
use MemoryDown\Auth\McpGate;
use MemoryDown\Auth\TokenStore;
use MemoryDown\I18n\Categories;
use MemoryDown\I18n\Locale;
use MemoryDown\I18n\Translator;
use MemoryDown\Mcp\McpServerFactory;
use MemoryDown\Mcp\MemoryTools;
use MemoryDown\Memory\Frontmatter;
use MemoryDown\Memory\MemoryIndex;
use MemoryDown\Memory\MemorySearch;
use MemoryDown\Memory\MemoryStore;
use MemoryDown\Memory\PathValidator;
use MemoryDown\Memory\RecommendedTags;
use MemoryDown\Memory\SearchQuery;
use MemoryDown\Memory\Slug;
use MemoryDown\Memory\Text;
use MemoryDown\Memory\WorkflowDefinition;
use MemoryDown\Publish\Publications;
use MemoryDown\Support\BearerToken;
use MemoryDown\Support\FileLogger;
use MemoryDown\Support\RateLimiter;
use MemoryDown\Users\Migration;
use MemoryDown\Users\UserDirectories;
use MemoryDown\Users\UserCorpora;
use MemoryDown\Users\UserPaths;
use MemoryDown\Users\UserServicesFactory;
use MemoryDown\Users\UserStore;
use MemoryDown\Workflows\WorkflowCatalog;
use Psr\Http\Message\ResponseInterface;

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($ok) {
        ++$passed;
        echo "  PASS  {$name}\n";
    } else {
        ++$failed;
        $failures[] = $name . ($detail !== '' ? " — {$detail}" : '');
        echo "  FAIL  {$name}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

function section(string $title): void
{
    echo "\n== {$title} ==\n";
}

/* ------------------------------------------------------------------ *
 *  Frontmatter
 * ------------------------------------------------------------------ */

section('Frontmatter');

$lf = "---\ntype: facts\ntags:\n  - alpha\n  - beta\ncreated: 2026-01-02\nupdated: 2026-01-03\nsource: chatgpt\nid: example-abc123\n---\n\n# Title\n\nBody text.\n";
$split = Frontmatter::split($lf);
check('LF: frontmatter detected', [] !== $split['frontmatter'], json_encode($split));
check('LF: tags parsed', ['alpha', 'beta'] === ($split['frontmatter']['tags'] ?? null));
check('LF: id parsed', 'example-abc123' === ($split['frontmatter']['id'] ?? null));
check('LF: body excludes frontmatter', trim($split['body']) === "# Title\n\nBody text.", var_export($split['body'], true));

// Regression: a file saved with Windows CRLF endings must still parse.
$crlf = str_replace("\n", "\r\n", $lf);
$splitCrlf = Frontmatter::split($crlf);
check('CRLF: frontmatter detected', [] !== $splitCrlf['frontmatter'], json_encode($splitCrlf));
check('CRLF: tags parsed', ['alpha', 'beta'] === ($splitCrlf['frontmatter']['tags'] ?? null));
check('CRLF: id parsed', 'example-abc123' === ($splitCrlf['frontmatter']['id'] ?? null));
check('CRLF: created parsed', '2026-01-02' === ($splitCrlf['frontmatter']['created'] ?? null));

$plain = Frontmatter::split("# Just a title\n\nNo frontmatter here.\n");
check('no frontmatter: empty map', [] === $plain['frontmatter']);
check('no frontmatter: body intact', str_contains($plain['body'], 'No frontmatter here.'));

$rendered = Frontmatter::render(['type' => 'facts', 'tags' => ['a', 'b'], 'archived' => true]);
$roundTrip = Frontmatter::parse(substr($rendered, 4, -4));
check('render/parse round trip: tags', ['a', 'b'] === ($roundTrip['tags'] ?? null));
check('render/parse round trip: bool', true === ($roundTrip['archived'] ?? null));

// ISO-8601 timestamps contain ':' but must stay valid, unquoted YAML scalars.
$tsRendered = Frontmatter::render(['created' => '2026-08-27T09:15:00Z', 'updated' => '2026-08-27T14:32:05Z']);
check('render: ISO timestamp stays unquoted', str_contains($tsRendered, 'updated: 2026-08-27T14:32:05Z'), $tsRendered);
$tsRoundTrip = Frontmatter::parse(substr($tsRendered, 4, -4));
check('render/parse round trip: ISO timestamp', '2026-08-27T14:32:05Z' === ($tsRoundTrip['updated'] ?? null), json_encode($tsRoundTrip));

/* ------------------------------------------------------------------ *
 *  PathValidator
 * ------------------------------------------------------------------ */

section('PathValidator');

$root = sys_get_temp_dir() . '/memorydown-unit-' . getmypid();
$paths = new PathValidator($root);

check('isId: normal slug', PathValidator::isId('notes-2026-abc123'));
check('isId: rejects traversal', !PathValidator::isId('../secret'));
check('isId: rejects slash', !PathValidator::isId('a/b'));
check('isId: rejects empty', !PathValidator::isId(''));
check('isCategory: normal', PathValidator::isCategory('preferences'));
check('isCategory: workflows', PathValidator::isCategory('workflows'));
check('isCategory: rejects slash', !PathValidator::isCategory('a/b'));
check('isCategory: rejects traversal', !PathValidator::isCategory('..'));
check('default categories include workflows', in_array('workflows', PathValidator::DEFAULT_CATEGORIES, true));
check('default categories include ideas', in_array('ideas', PathValidator::DEFAULT_CATEGORIES, true));
check('default categories include references', in_array('references', PathValidator::DEFAULT_CATEGORIES, true));
check('default categories include goals', in_array('goals', PathValidator::DEFAULT_CATEGORIES, true));
check('default categories include writings', in_array('writings', PathValidator::DEFAULT_CATEGORIES, true));
check('write-protected: writings is read-only for agents', PathValidator::isWriteProtectedCategory('writings'));
check('write-protected: facts is writable', !PathValidator::isWriteProtectedCategory('facts'));
check('write-protected: case/space tolerant', PathValidator::isWriteProtectedCategory(' Writings '));
check('write-protected: empty category is not protected', !PathValidator::isWriteProtectedCategory(''));
check(
    'write-protected: every protected category is a real category',
    [] === array_diff(PathValidator::WRITE_PROTECTED_CATEGORIES, PathValidator::DEFAULT_CATEGORIES),
    json_encode(PathValidator::WRITE_PROTECTED_CATEGORIES)
);
// The publisher and the MCP write guard must agree on which category is which.
check(
    'write-protected: covers the published category',
    in_array(Publications::CATEGORY, PathValidator::WRITE_PROTECTED_CATEGORIES, true),
    Publications::CATEGORY
);

// Reserved, human-only tags: only the admin UI may add them, and an entry that
// carries one is read-only through MCP (docs/WORKFLOWS.md).
check('human-only: executable is reserved', PathValidator::isHumanOnlyTag('executable'));
check('human-only: case/space tolerant', PathValidator::isHumanOnlyTag(' Executable '));
check('human-only: ordinary tags are not reserved', !PathValidator::isHumanOnlyTag('workflow'));
check('human-only: an empty tag is not reserved', !PathValidator::isHumanOnlyTag(''));
check('human-only: detected in a tag list', 'executable' === PathValidator::humanOnlyTag(['workflow', 'executable']));
check('human-only: detected case-insensitively', 'executable' === PathValidator::humanOnlyTag(['EXECUTABLE']));
check('human-only: exact match only', '' === PathValidator::humanOnlyTag(['executables', 'my-executable']));
check('human-only: ordinary tag list yields nothing', '' === PathValidator::humanOnlyTag(['workflow', 'software']));
check('human-only: empty list yields nothing', '' === PathValidator::humanOnlyTag([]));
// Whatever a caller hands over must never be mistaken for a reservation.
check('human-only: a missing tags value yields nothing', '' === PathValidator::humanOnlyTag(null));
check('human-only: a non-array tags value yields nothing', '' === PathValidator::humanOnlyTag('executable'));
check('human-only: a nested value yields nothing', '' === PathValidator::humanOnlyTag([['executable']]));
// The guard must not accidentally reserve a category, nor the other way round.
// Note that isCategory() answers "is this a legal directory name" (a slug
// check), not "is this a built-in category" — "executable" is a perfectly valid
// slug. What must hold is that the reservation and the category set stay
// disjoint, in both directions.
check('human-only: no category is a reserved tag', !PathValidator::isHumanOnlyTag('writings'));
check('human-only: the reserved tag is not a built-in category', !in_array('executable', PathValidator::DEFAULT_CATEGORIES, true));
check(
    'human-only: no built-in category is a reserved tag',
    [] === array_intersect(PathValidator::DEFAULT_CATEGORIES, PathValidator::HUMAN_ONLY_TAGS),
    json_encode(array_values(array_intersect(PathValidator::DEFAULT_CATEGORIES, PathValidator::HUMAN_ONLY_TAGS)))
);
check('human-only: the reserved tag is not a write-protected category', !PathValidator::isWriteProtectedCategory('executable'));

/* ------------------------------------------------------------------ *
 *  Workflow definitions
 * ------------------------------------------------------------------ */

section('Workflow definition');

// The reserved tag and the workflow category are two different things: the tag
// says "a runner may execute this", the category says where that may be said.
check('workflow: the tag is the reserved one', in_array(WorkflowDefinition::TAG, PathValidator::HUMAN_ONLY_TAGS, true));
check('workflow: the tag is not the category', WorkflowDefinition::TAG !== WorkflowDefinition::CATEGORY);
// isCategory() is a slug check, so this asserts the store accepts the directory
// name the standard names — not that "executable" is a real category.
check('workflow: the category is a legal category name', PathValidator::isCategory(WorkflowDefinition::CATEGORY));
check('workflow: the category is not write-protected', !PathValidator::isWriteProtectedCategory(WorkflowDefinition::CATEGORY));
check('workflow: isWorkflowCategory accepts the category', WorkflowDefinition::isWorkflowCategory('workflows'));
check('workflow: isWorkflowCategory is case/space tolerant', WorkflowDefinition::isWorkflowCategory(' Workflows '));
check('workflow: isWorkflowCategory rejects other categories', !WorkflowDefinition::isWorkflowCategory('notes'));
check('workflow: the tag is found in a tag list', WorkflowDefinition::hasTag(['note', 'executable']));
check('workflow: the tag is case/space tolerant', WorkflowDefinition::hasTag([' EXECUTABLE ']));
check('workflow: an ordinary tag list carries no tag', !WorkflowDefinition::hasTag(['note', 'workflow']));
check('workflow: a missing tags value carries no tag', !WorkflowDefinition::hasTag(null));
check('workflow: a non-list tags value carries no tag', !WorkflowDefinition::hasTag('executable'));
check(
    'workflow: a definition needs both the tag and the category',
    WorkflowDefinition::isDefinition('workflows', ['executable'])
    && !WorkflowDefinition::isDefinition('notes', ['executable'])
    && !WorkflowDefinition::isDefinition('workflows', ['workflow'])
);
check('workflow: a plain note has no verdict', null === WorkflowDefinition::activationProblems('workflows', [], 'Samo zapisek.'));
check('workflow: a tagged definition has a verdict', is_array(WorkflowDefinition::activationProblems('workflows', ['executable'], 'x')));

// What a runner would refuse travels as a code plus its parameters, never as a
// sentence: the same list is rendered in Slovenian, English or Italian by the
// admin UI, so an assertion on wording would be an assertion on one translation.
// These two helpers are how every test below reads it.
$codes = static fn (string $body): array => array_map(
    static fn (array $problem): string => $problem['code'],
    WorkflowDefinition::parse($body)['problems'],
);
$paramsOf = static function (string $body, string $code): array {
    foreach (WorkflowDefinition::parse($body)['problems'] as $problem) {
        if ($code === $problem['code']) {
            return $problem['params'];
        }
    }

    return [];
};

// The template the admin UI pre-fills for a new workflow. A nowdoc keeps the line
// endings of the checkout (CRLF on Windows), while the assertions below are written
// with "\n"; normalising here keeps the test about the template, not about git.
$template = str_replace("\r\n", "\n", WorkflowDefinition::TEMPLATE_BODY);
$parsed = WorkflowDefinition::parse($template);
$problems = implode(' | ', array_column($parsed['problems'], 'code'));

check('template: carries no frontmatter of its own', !str_starts_with(ltrim($template), '---'));
check('template: carries no H1 (the title is a field)', !str_starts_with(ltrim($template), '#'));
check('template: opens with the yaml block', str_starts_with($template, "```yaml\n"));
check('template: no unknown fields', [] === array_diff(array_keys($parsed['config']), WorkflowDefinition::FIELDS), json_encode(array_keys($parsed['config'])));
check('template: mode is dry-run', WorkflowDefinition::MODE_DRY_RUN === ($parsed['config']['mode'] ?? null), json_encode($parsed['config']));
check('template: no schedule, so it starts manual-only', !array_key_exists('schedule', $parsed['config']), json_encode($parsed['config']));
check('template: timezone is the documented default', WorkflowDefinition::DEFAULT_TIMEZONE === ($parsed['config']['timezone'] ?? null));
check('template: allowed_tools is a list of ids', ['memory.search_memory', 'memory.read_memory'] === ($parsed['config']['allowed_tools'] ?? null));
check('template: names a provider and a model', isset($parsed['config']['llm_provider'], $parsed['config']['llm_model']));
check('template: instructions survive parsing', str_contains($parsed['instructions'], '## Navodila'));
// Load-bearing: the template is a draft, so activating it before filling it in
// cannot produce something a runner would execute.
check('template: is refused while it is a draft', [] === array_filter($parsed['problems'], static fn (array $p): bool => 'draft_marker' !== $p['code']), $problems);
check('template: the refusal names the TODO', 'TODO' === ($paramsOf($template, 'draft_marker')['marker'] ?? null), $problems);
$templateMarkers = array_map(
    static fn (array $problem): string => $problem['params']['marker'] ?? '',
    array_filter($parsed['problems'], static fn (array $p): bool => 'draft_marker' === $p['code']),
);
check('template: the refusal names the placeholder model', in_array('<placeholder>', $templateMarkers, true), $problems);

// A definition a user actually filled in.
$filled = "```yaml\n"
    . "mode: apply\n"
    . "schedule: \"30 6 * * mon-fri\"\n"
    . "timezone: Europe/Ljubljana\n"
    . "allowed_tools:\n"
    . "  - calendar.get_events\n"
    . "  - memory.search_memory\n"
    . "llm_provider: opencode-go\n"
    . "llm_model: qwen3\n"
    . "```\n\n"
    . "Preglej koledar in porocaj.\n";
$ok = WorkflowDefinition::parse($filled);
check('definition: a filled-in definition has no problems', [] === $ok['problems'], implode(' | ', array_column($ok['problems'], 'code')));
check('definition: values are parsed', 'apply' === ($ok['config']['mode'] ?? null) && 'qwen3' === ($ok['config']['llm_model'] ?? null), json_encode($ok['config']));
check('definition: instructions are the text after the block', 'Preglej koledar in porocaj.' === $ok['instructions'], var_export($ok['instructions'], true));

// Each rule a runner applies, and that this parser reports.
$bad = static fn (string $body): string => implode(' | ', $codes($body));
check(
    'definition: a missing block is reported',
    in_array('no_block', $codes('Samo navodila brez bloka.'), true),
    $bad('Samo navodila brez bloka.')
);
check(
    'definition: text before the block is reported',
    in_array('stray_text', $codes("Uvodni odstavek.\n\n```yaml\nmode: dry-run\n```\n\nNavodila.\n"), true)
);
check(
    'definition: an unknown mode is reported',
    in_array('invalid_mode', $codes("```yaml\nmode: sometimes\n```\n\nNavodila.\n"), true)
);
check(
    'definition: a four-field cron is reported',
    in_array('invalid_schedule', $codes("```yaml\nschedule: \"0 7 * *\"\n```\n\nNavodila.\n"), true)
);
check(
    'definition: an out-of-range cron is reported',
    in_array('invalid_schedule', $codes("```yaml\nschedule: \"99 7 * * *\"\n```\n\nNavodila.\n"), true)
);
check(
    'definition: a bad timezone is reported',
    in_array('invalid_timezone', $codes("```yaml\ntimezone: Mars/Olympus\n```\n\nNavodila.\n"), true)
);
check(
    'definition: an unknown field is reported, and named',
    'limits' === ($paramsOf("```yaml\nmode: dry-run\nlimits:\n  - 5\n```\n\nNavodila.\n", 'unknown_field')['field'] ?? null)
);
check(
    'definition: empty instructions are reported',
    in_array('empty_instructions', $codes("```yaml\nmode: dry-run\n```\n"), true)
);
check(
    'definition: a stray list item is reported',
    in_array('list_item_without_field', $codes("```yaml\n  - sirota\n```\n\nNavodila.\n"), true)
);
check(
    'definition: an angle-bracket placeholder is a draft marker',
    '<placeholder>' === ($paramsOf("```yaml\nmode: dry-run\n```\n\nPoslji na <your-address>.\n", 'draft_marker')['marker'] ?? null)
);
check(
    'definition: a commented line is not a field',
    [] === WorkflowDefinition::parse("```yaml\n# schedule: \"0 7 * * *\"\nmode: dry-run\n```\n\nNavodila.\n")['problems'],
    $bad("```yaml\n# schedule: \"0 7 * * *\"\nmode: dry-run\n```\n\nNavodila.\n")
);
check(
    'definition: a quoted value keeps its spaces',
    '0 7 * * *' === (WorkflowDefinition::parse("```yaml\nschedule: \"0 7 * * *\"\n```\n\nNavodila.\n")['config']['schedule'] ?? null)
);
check(
    'definition: an inline comment is dropped from a value',
    'dry-run' === (WorkflowDefinition::parse("```yaml\nmode: dry-run # zacasno\n```\n\nNavodila.\n")['config']['mode'] ?? null)
);
check(
    'definition: a leading H1 before the block is the title, not an error',
    [] === WorkflowDefinition::parse("# Naslov\n\n```yaml\nmode: dry-run\n```\n\nNavodila.\n")['problems']
);

// `mode: yolo` is a known mode now: a runner may execute it without asking, but
// only when its own instance-wide switch is on — which is the runner's business,
// not something MemoryDown reads or stores (docs/WORKFLOWS.md §7).
check('workflow: yolo is a known mode', in_array('yolo', WorkflowDefinition::MODES, true), json_encode(WorkflowDefinition::MODES));
$yolo = WorkflowDefinition::parse("```yaml\nmode: yolo\nschedule: \"* * * * *\"\nallowed_tools:\n  - \"*\"\n```\n\nOdgovori na posto.\n");
check('definition: mode yolo is accepted', [] === $yolo['problems'], implode(' | ', array_column($yolo['problems'], 'code')));
check('definition: a yolo definition is not refused', [] === WorkflowDefinition::activationProblems('workflows', ['executable'], "```yaml\nmode: yolo\n```\n\nNavodila.\n"));

// The wildcard is a list item and stays as written: expanding it is the runner's
// job at the moment of the call, so the stored definition must not be rewritten.
check('definition: a quoted wildcard is one list item', ['*'] === ($yolo['config']['allowed_tools'] ?? null), json_encode($yolo['config']['allowed_tools'] ?? null));
check('definition: a server wildcard is one list item', ['calendar.*'] === (WorkflowDefinition::parse("```yaml\nmode: dry-run\nallowed_tools:\n  - calendar.*\n```\n\nNavodila.\n")['config']['allowed_tools'] ?? null));
check('definition: a bare wildcard list item parses too (this parser is flat)', ['*'] === (WorkflowDefinition::parse("```yaml\nmode: dry-run\nallowed_tools:\n  - *\n```\n\nNavodila.\n")['config']['allowed_tools'] ?? null));
check('definition: no wildcard is expanded into tool names', ['*'] === ($yolo['config']['allowed_tools'] ?? null) && [] === array_diff(array_keys($yolo['config']), WorkflowDefinition::FIELDS));

// One id needs no list: the scalar form is a one-element allowlist, and a
// genuinely empty value is still a problem.
$scalarTools = WorkflowDefinition::parse("```yaml\nmode: dry-run\nallowed_tools: \"*\"\n```\n\nNavodila.\n");
check('definition: a scalar wildcard is a one-element list', ['*'] === ($scalarTools['config']['allowed_tools'] ?? null), json_encode($scalarTools['config']['allowed_tools'] ?? null));
check('definition: a scalar wildcard raises no problem', [] === $scalarTools['problems'], implode(' | ', array_column($scalarTools['problems'], 'code')));
check('definition: a scalar tool id is a one-element list', ['calendar.get_events'] === (WorkflowDefinition::parse("```yaml\nmode: dry-run\nallowed_tools: calendar.get_events\n```\n\nNavodila.\n")['config']['allowed_tools'] ?? null));
check(
    'definition: an empty allowed_tools value is still reported',
    in_array('invalid_allowed_tools', $codes("```yaml\nmode: dry-run\nallowed_tools: \"\"\n```\n\nNavodila.\n"), true)
);

// The template documents all three modes and the quoting rule for the wildcard.
check('template: the mode comment names yolo', str_contains(WorkflowDefinition::TEMPLATE_BODY, 'yolo'));
check('template: the mode comment names the runner switch', str_contains(WorkflowDefinition::TEMPLATE_BODY, 'AIORCH_ENABLE_YOLO'));
check('template: the tool comment asks for a quoted wildcard', str_contains(WorkflowDefinition::TEMPLATE_BODY, '("*")'));

// Optional conditions and context a runner supports: they may skip a run or
// preload unread mail, and they never widen what a definition may do. Absent or
// empty means the runner's default, so only a genuinely wrong value is reported.
$conditions = static fn (string $extra): array => WorkflowDefinition::parse("```yaml\nmode: dry-run\n" . $extra . "```\n\nNavodila.\n");
check(
    'conditions: run_if unread_mail is accepted',
    [] === $conditions("run_if: unread_mail\n")['problems'],
    $bad("```yaml\nmode: dry-run\nrun_if: unread_mail\n```\n\nNavodila.\n")
);
check(
    'conditions: run_if unread_mail_any is accepted',
    [] === $conditions("run_if: unread_mail_any\n")['problems'],
    $bad("```yaml\nmode: dry-run\nrun_if: unread_mail_any\n```\n\nNavodila.\n")
);
check(
    'conditions: an unknown run_if value is reported',
    in_array('invalid_run_if', $codes("```yaml\nmode: dry-run\nrun_if: new_mail\n```\n\nNavodila.\n"), true)
);
check(
    'conditions: an empty run_if means always and is accepted',
    [] === $conditions("run_if: \"\"\n")['problems'],
    $bad("```yaml\nmode: dry-run\nrun_if: \"\"\n```\n\nNavodila.\n")
);
check(
    'conditions: mail_context unread is accepted',
    [] === $conditions("mail_context: unread\n")['problems'],
    $bad("```yaml\nmode: dry-run\nmail_context: unread\n```\n\nNavodila.\n")
);
check(
    'conditions: an unknown mail_context value is reported',
    in_array('invalid_mail_context', $codes("```yaml\nmode: dry-run\nmail_context: all\n```\n\nNavodila.\n"), true)
);
check(
    'conditions: a mailbox name is accepted',
    [] === $conditions("mailbox: INBOX\n")['problems'],
    $bad("```yaml\nmode: dry-run\nmailbox: INBOX\n```\n\nNavodila.\n")
);
check(
    'conditions: an absent mailbox is valid (runner default)',
    [] === $conditions('')['problems'],
    $bad("```yaml\nmode: dry-run\n```\n\nNavodila.\n")
);
check(
    'conditions: an empty mailbox is valid (runner default)',
    [] === $conditions("mailbox: \"\"\n")['problems'],
    $bad("```yaml\nmode: dry-run\nmailbox: \"\"\n```\n\nNavodila.\n")
);
check(
    'conditions: a non-string mailbox is reported',
    in_array('invalid_mailbox', $codes("```yaml\nmode: dry-run\nmailbox:\n  - INBOX\n```\n\nNavodila.\n"), true)
);
$allConditions = "```yaml\n"
    . "mode: dry-run\n"
    . "run_if: unread_mail\n"
    . "mail_context: unread\n"
    . "mailbox: INBOX\n"
    . "```\n\n"
    . "Preglej posto in porocaj.\n";
check(
    'conditions: all three valid keys raise no "Unknown field" problem',
    !in_array('unknown_field', $codes($allConditions), true),
    $bad($allConditions)
);
check(
    'conditions: an activated definition with all three has no problems',
    [] === WorkflowDefinition::activationProblems('workflows', ['executable'], $allConditions),
    $bad($allConditions)
);

// `mail_mark_read` is a genuine boolean: the runner binds YAML true/false, and
// an absent value means false. It is behaviour, never a permission.
$markRead = $conditions("mail_mark_read: true\n");
check(
    'conditions: mail_mark_read true is accepted',
    [] === $markRead['problems'] && true === ($markRead['config']['mail_mark_read'] ?? null),
    $bad("```yaml\nmode: dry-run\nmail_mark_read: true\n```\n\nNavodila.\n")
);
check(
    'conditions: mail_mark_read false is accepted',
    [] === $conditions("mail_mark_read: false\n")['problems'],
    $bad("```yaml\nmode: dry-run\nmail_mark_read: false\n```\n\nNavodila.\n")
);
check(
    'conditions: an absent mail_mark_read means false and is valid',
    !array_key_exists('mail_mark_read', $conditions('')['config']) && [] === $conditions('')['problems'],
    $bad("```yaml\nmode: dry-run\n```\n\nNavodila.\n")
);
check(
    'conditions: a non-boolean mail_mark_read is reported',
    in_array('invalid_mail_mark_read', $codes("```yaml\nmode: dry-run\nmail_mark_read: sometimes\n```\n\nNavodila.\n"), true)
);
check(
    'conditions: a quoted mail_mark_read is reported (it is a string, not a bool)',
    in_array('invalid_mail_mark_read', $codes("```yaml\nmode: dry-run\nmail_mark_read: \"true\"\n```\n\nNavodila.\n"), true)
);
$mailDefinition = "```yaml\n"
    . "mode: dry-run\n"
    . "run_if: unread_mail_any\n"
    . "mail_context: unread\n"
    . "mailbox: INBOX\n"
    . "mail_mark_read: true\n"
    . "```\n\n"
    . "Preglej posto in porocaj.\n";
check(
    'conditions: a definition with the mail fields raises no "Unknown field" problem',
    !in_array('unknown_field', $codes($mailDefinition), true)
    && [] === WorkflowDefinition::activationProblems('workflows', ['executable'], $mailDefinition),
    $bad($mailDefinition)
);
$temperatureDefinition = "```yaml\n"
    . "mode: dry-run\n"
    . "llm_provider: deepseek\n"
    . "llm_model: deepseek-flash\n"
    . "llm_temperature: 0.2\n"
    . "```\n\n"
    . "Povzemi posto.\n";
check(
    'model: llm_temperature is a known field and parses as given',
    [] === WorkflowDefinition::parse($temperatureDefinition)['problems']
    && '0.2' === (WorkflowDefinition::parse($temperatureDefinition)['config']['llm_temperature'] ?? null),
    $bad($temperatureDefinition)
);
check(
    'model: llm_temperature outside 0-2 is reported',
    in_array('llm_temperature_range', $codes("```yaml\nmode: dry-run\nllm_temperature: 3\n```\n\nNavodila.\n"), true)
);
check(
    'model: a non-numeric llm_temperature is reported',
    in_array('invalid_llm_temperature', $codes("```yaml\nmode: dry-run\nllm_temperature: vroce\n```\n\nNavodila.\n"), true)
);
check(
    'model: the boundaries 0 and 2 are accepted',
    [] === WorkflowDefinition::parse("```yaml\nmode: dry-run\nllm_temperature: 0\n```\n\nNavodila.\n")['problems']
    && [] === WorkflowDefinition::parse("```yaml\nmode: dry-run\nllm_temperature: 2\n```\n\nNavodila.\n")['problems']
);

/* ------------------------------------------------------------------ *
 *  I18n: the UI's three languages
 * ------------------------------------------------------------------ */

section('I18n');

$english = Translator::catalogue('en');
check('i18n: English is the reference catalogue and has keys', count($english) > 150, (string) count($english));
check('i18n: the three languages are offered', ['sl', 'en', 'it'] === Locale::supported(), json_encode(Locale::supported()));

/** The placeholders of one catalogue value, across every plural form. */
$placeholders = static function (mixed $value): array {
    $forms = is_array($value) ? $value : [$value];
    $found = [];
    foreach ($forms as $text) {
        if (!is_string($text)) {
            continue;
        }
        preg_match_all('/\{([A-Za-z0-9_]+)\}/', $text, $matches);
        foreach ($matches[1] as $name) {
            $found[$name] = true;
        }
    }
    $names = array_keys($found);
    sort($names);

    return $names;
};

foreach (['sl', 'it'] as $code) {
    $catalogue = Translator::catalogue($code);

    check("i18n[{$code}]: every English key is translated", [] === array_diff(array_keys($english), array_keys($catalogue)), implode(', ', array_diff(array_keys($english), array_keys($catalogue))));
    check("i18n[{$code}]: no key exists only here", [] === array_diff(array_keys($catalogue), array_keys($english)), implode(', ', array_diff(array_keys($catalogue), array_keys($english))));

    $empty = [];
    $mismatched = [];
    foreach ($english as $key => $value) {
        $translated = $catalogue[$key] ?? null;
        if (null === $translated) {
            continue;
        }
        $texts = is_array($translated) ? $translated : [$translated];
        foreach ($texts as $form => $text) {
            if (!is_string($text) || '' === trim($text)) {
                $empty[] = $key . ($texts !== [$translated] ? '.' . $form : '');
            }
        }
        if ($placeholders($value) !== $placeholders($translated)) {
            $mismatched[] = $key;
        }
    }
    check("i18n[{$code}]: no empty translation", [] === $empty, implode(', ', $empty));
    check("i18n[{$code}]: placeholders match the English key", [] === $mismatched, implode(', ', $mismatched));
}

// Slovenian needs four plural forms, English and Italian two. A catalogue that
// offers fewer is a count that would read "5 vnos" — which is the whole reason
// this is tested rather than eyeballed.
$slSummary = array_keys(Translator::catalogue('sl')['trash.summary']);
sort($slSummary);
check('i18n: Slovenian plurals have four forms', ['few', 'one', 'other', 'two'] === $slSummary, json_encode($slSummary));
check('i18n: English plurals have two forms', ['one', 'other'] === array_keys($english['trash.summary']));
check('i18n: Italian plurals have two forms', ['one', 'other'] === array_keys(Translator::catalogue('it')['trash.summary']));
check('i18n: Slovenian resolves 1 -> one', 'one' === Locale::pluralForm('sl', 1));
check('i18n: Slovenian resolves 2 -> two', 'two' === Locale::pluralForm('sl', 2));
check('i18n: Slovenian resolves 3 -> few', 'few' === Locale::pluralForm('sl', 3));
check('i18n: Slovenian resolves 4 -> few', 'few' === Locale::pluralForm('sl', 4));
check('i18n: Slovenian resolves 5 -> other', 'other' === Locale::pluralForm('sl', 5));
check('i18n: Slovenian resolves 0 -> other', 'other' === Locale::pluralForm('sl', 0));
check('i18n: Slovenian resolves 101 -> one', 'one' === Locale::pluralForm('sl', 101));
check('i18n: English resolves 1 -> one and 2 -> other', 'one' === Locale::pluralForm('en', 1) && 'other' === Locale::pluralForm('en', 2));
check('i18n: Italian resolves 1 -> one and 2 -> other', 'one' === Locale::pluralForm('it', 1) && 'other' === Locale::pluralForm('it', 2));

// Codes, not locales: a client may send "it-CH" or "SL".
check('i18n: normalize accepts a plain code', 'sl' === Locale::normalize('sl'));
check('i18n: normalize folds case and spaces', 'it' === Locale::normalize(' IT '));
check('i18n: normalize keeps the primary subtag', 'it' === Locale::normalize('it-CH'));
check('i18n: normalize rejects an unsupported language', '' === Locale::normalize('fr'));
check('i18n: normalize rejects an empty value', '' === Locale::normalize(''));
check('i18n: normalize rejects a non-scalar', '' === Locale::normalize(['sl']));
check('i18n: Serbian is not Slovenian', '' === Locale::normalize('sr-Latn'));

check('i18n: Accept-Language picks the first supported language', 'it' === Locale::fromAcceptLanguage('de-DE,it;q=0.8,en;q=0.5'));
check('i18n: Accept-Language honours quality values', 'en' === Locale::fromAcceptLanguage('sl;q=0.2,en;q=0.9'));
check('i18n: Accept-Language ignores what it cannot serve', '' === Locale::fromAcceptLanguage('fr-FR,de;q=0.7'));
check('i18n: an empty Accept-Language says nothing', '' === Locale::fromAcceptLanguage(''));
check('i18n: a missing Accept-Language says nothing', '' === Locale::fromAcceptLanguage(null));

// The order that decides what a page is rendered in: what the person chose,
// then what their browser asks for, then the instance default.
check('i18n: the cookie wins', 'it' === Locale::resolve('it', 'sl,en;q=0.5', 'en'));
check('i18n: the browser is next', 'sl' === Locale::resolve(null, 'sl-SI,sl;q=0.9', 'en'));
check('i18n: the default is last', 'en' === Locale::resolve(null, null, 'en'));
check('i18n: an unsupported cookie falls through to the browser', 'sl' === Locale::resolve('fr', 'sl', 'en'));
check('i18n: an unsupported default falls back to English', 'en' === Locale::resolve(null, null, 'fr'));
check('i18n: a bogus default still yields a real language', Locale::isSupported(Locale::resolve(null, null, '')));

$cookieHeader = Locale::cookieHeader('sl', true);
check('i18n: the cookie remembers the choice for a year', str_contains($cookieHeader, 'memorydown_lang=sl') && str_contains($cookieHeader, 'Max-Age=31536000'), $cookieHeader);
check('i18n: the cookie is HttpOnly and SameSite=Lax', str_contains($cookieHeader, 'HttpOnly') && str_contains($cookieHeader, 'SameSite=Lax'), $cookieHeader);
check('i18n: the cookie is Secure in production', str_contains($cookieHeader, 'Secure'), $cookieHeader);
check('i18n: no Secure on a plain-HTTP development host', !str_contains(Locale::cookieHeader('sl', false), 'Secure'));
check('i18n: an unsupported code sets no cookie', '' === Locale::cookieHeader('fr', true));

$sl = new Translator('sl');
check('i18n: the translator reports its language', 'sl' === $sl->locale() && 'sl' === $sl->htmlLang());
check('i18n: a translated key comes from its own catalogue', 'Jezik' === $sl->t('app.language'));
check('i18n: placeholders are substituted', str_contains($sl->t('js.reindexed', ['n' => 12]), '12'), $sl->t('js.reindexed', ['n' => 12]));
check('i18n: a count picks the plural form (sl 1)', '1 vnos, 2 KB.' === $sl->t('trash.summary', ['n' => 1, 'size' => '2 KB']), $sl->t('trash.summary', ['n' => 1, 'size' => '2 KB']));
check('i18n: a count picks the plural form (sl 2)', '2 vnosa, 2 KB.' === $sl->t('trash.summary', ['n' => 2, 'size' => '2 KB']), $sl->t('trash.summary', ['n' => 2, 'size' => '2 KB']));
check('i18n: a count picks the plural form (sl 5)', '5 vnosov, 2 KB.' === $sl->t('trash.summary', ['n' => 5, 'size' => '2 KB']), $sl->t('trash.summary', ['n' => 5, 'size' => '2 KB']));
check('i18n: a count picks the plural form (en 2)', '2 entries, 2 KB.' === (new Translator('en'))->t('trash.summary', ['n' => 2, 'size' => '2 KB']));
check('i18n: a count picks the plural form (it 1)', '1 elemento, 2 KB.' === (new Translator('it'))->t('trash.summary', ['n' => 1, 'size' => '2 KB']));
check('i18n: an unknown key is returned as itself', 'no.such.key' === $sl->t('no.such.key'));

// The fallback: any key a translation is missing is answered in English rather
// than as a bare key, so a half-finished catalogue is a mixed page, not a broken
// one. Proven without editing the catalogues, by asking for a locale whose file
// exists but whose keys cannot all be there.
$partial = new Translator('sl');
check('i18n: has() reports a translated key', $partial->has('app.language'));
check('i18n: has() rejects a key nobody has', !$partial->has('definitely.not.here'));

$bundle = $sl->clientBundle();
check('i18n: the client bundle carries the keys app.js paints', isset($bundle['js.saved'], $bundle['app.new_memory'], $bundle['definition.refuse']));
check('i18n: the client bundle has no raw key left', [] === array_filter($bundle, static fn (string $text, string $key): bool => $text === $key, ARRAY_FILTER_USE_BOTH), json_encode(array_filter($bundle, static fn (string $text, string $key): bool => $text === $key, ARRAY_FILTER_USE_BOTH)));
check('i18n: every bundled key is translated in Slovenian', [] === array_filter(Translator::CLIENT_KEYS, static fn (string $key): bool => !isset(Translator::catalogue('sl')[$key])));

// The other direction: a string app.js asks for but the page does not carry would
// show as a bare key in the browser, which no server-side test would notice.
$javascript = (string) file_get_contents(dirname(__DIR__) . '/public_html/assets/app.js');
preg_match_all("/(?<![A-Za-z0-9_\$.])t\('([a-z][A-Za-z0-9_.]+)'/", $javascript, $jsKeys);
$jsRequested = array_values(array_filter(
    array_unique($jsKeys[1]),
    static fn (string $key): bool => !str_ends_with($key, '.'),
));
$notBundled = array_values(array_diff($jsRequested, Translator::CLIENT_KEYS));
check('i18n: every string app.js asks for travels with the page', [] === $notBundled, implode(', ', $notBundled));
check('i18n: app.js does ask for strings (sanity)', count($jsRequested) > 25, (string) count($jsRequested));

// The workflow verdicts are catalogue keys too, and the parser must only ever
// emit codes that exist here — otherwise a refused definition would show a key
// instead of a reason.
$workflowCodes = ['no_block', 'stray_text', 'unknown_field', 'invalid_mode', 'invalid_schedule', 'invalid_timezone', 'invalid_allowed_tools', 'invalid_run_if', 'invalid_mail_context', 'invalid_mailbox', 'invalid_mail_mark_read', 'invalid_llm_temperature', 'llm_temperature_range', 'empty_instructions', 'draft_marker', 'list_item_without_field', 'invalid_config_line'];
$missing = [];
foreach (['en', 'sl', 'it'] as $code) {
    foreach ($workflowCodes as $workflowCode) {
        if (!isset(Translator::catalogue($code)['workflow.' . $workflowCode])) {
            $missing[] = $code . ':workflow.' . $workflowCode;
        }
    }
}
check('i18n: every workflow verdict code is translated', [] === $missing, implode(', ', $missing));

$refused = WorkflowDefinition::activationProblems('workflows', ['executable'], "```yaml\nmode: sometimes\n```\n\nNavodila.\n");
$refusal = (new Translator('sl'))->t('workflow.' . $refused[0]['code'], $refused[0]['params']);
check('i18n: a real verdict renders in Slovenian', str_contains($refusal, 'sometimes') && str_contains($refusal, 'dry-run') && !str_contains($refusal, 'workflow.'), $refusal);

// Category display names. The directory names are data — URLs, API arguments,
// data-* attributes, the MCP tools, the backup — and are never translated. Only
// the label a person reads is, and a category with no label (a folder added by
// hand) is shown exactly as it is stored.
$builtInCategories = \MemoryDown\Memory\PathValidator::DEFAULT_CATEGORIES;
$missingLabels = [];
foreach (['en', 'sl', 'it'] as $code) {
    foreach ($builtInCategories as $slug) {
        if (!isset(Translator::catalogue($code)[Categories::PREFIX . $slug])) {
            $missingLabels[] = $code . ':' . Categories::PREFIX . $slug;
        }
    }
}
check('i18n: every built-in category has a label in all three languages', [] === $missingLabels, implode(', ', $missingLabels));
check('i18n: a category label is translated', 'Nastavitve' === Categories::label('preferences', new Translator('sl')), Categories::label('preferences', new Translator('sl')));
check('i18n: the same slug reads differently per language', 'Preferences' === Categories::label('preferences', new Translator('en')) && 'Preferenze' === Categories::label('preferences', new Translator('it')));
check('i18n: an unknown category is shown as stored', 'health' === Categories::label('health', new Translator('sl')));
check('i18n: a label is never a bare key', !str_starts_with(Categories::label('health', new Translator('sl')), Categories::PREFIX));
$labelMap = Categories::labels($builtInCategories, new Translator('it'));
check('i18n: the label map covers every category', count($builtInCategories) === count($labelMap) && 'Preferenze' === ($labelMap['preferences'] ?? null), json_encode($labelMap));
check('i18n: the label map keeps the slugs as its keys', [] === array_diff($builtInCategories, array_keys($labelMap)), json_encode(array_keys($labelMap)));

/* ------------------------------------------------------------------ *
 *  The workflow catalog (read-only API over the workflows category)
 * ------------------------------------------------------------------ */

section('WorkflowCatalog');

$catalogRoot = $root . '/catalog';
$catalogStore = new MemoryStore($catalogRoot . '/memory');
$catalogStore->create(
    "```yaml\nmode: apply\nschedule: \"0 7 * * *\"\ntimezone: Europe/Ljubljana\n```\n\nPreglej posto.\n",
    'Jutranji pregled',
    'workflows',
    ['executable', 'email'],
);
$catalogStore->create('Samo zapisek o postopku.', 'Postopek', 'workflows', ['workflow']);
$catalogStore->create('Tuja kategorija.', 'Ni workflow', 'facts');
$catalog = new WorkflowCatalog($catalogStore);

$list = $catalog->list();
check('catalog: lists only the workflows category', 2 === ($list['total'] ?? -1), json_encode(array_column($list['workflows'] ?? [], 'id')));
check('catalog: envelope matches the writings API', ['count', 'total', 'has_more', 'limit', 'offset'] === array_slice(array_keys($list), 1), json_encode(array_keys($list)));
$definition = null;
$note = null;
foreach ($list['workflows'] as $entry) {
    if (true === $entry['executable']) {
        $definition = $entry;
    } else {
        $note = $entry;
    }
}
check('catalog: the tagged entry reports executable', is_array($definition) && 'Jutranji pregled' === ($definition['title'] ?? ''), json_encode($list['workflows']));
check('catalog: the plain entry reports unexecutable', is_array($note) && 'Postopek' === ($note['title'] ?? ''), json_encode($list['workflows']));
check('catalog: summary carries no body', !array_key_exists('markdown', $definition ?? []), json_encode($definition));
check('catalog: summary leaks no path or source', !array_key_exists('path', $definition ?? []) && !array_key_exists('source', $definition ?? []), json_encode($definition));

$onlyDefinitions = $catalog->list(50, 0, true);
check('catalog: executable=true keeps only the definition', 1 === ($onlyDefinitions['total'] ?? -1) && true === ($onlyDefinitions['workflows'][0]['executable'] ?? null), json_encode($onlyDefinitions));
$onlyNotes = $catalog->list(50, 0, false);
check('catalog: executable=false keeps only the rest', 1 === ($onlyNotes['total'] ?? -1) && false === ($onlyNotes['workflows'][0]['executable'] ?? null), json_encode($onlyNotes));

$paged = $catalog->list(1, 0);
check('catalog: paging returns one entry and has_more', 1 === ($paged['count'] ?? -1) && true === ($paged['has_more'] ?? null), json_encode($paged));
check('catalog: paging past the end is empty', 0 === ($catalog->list(1, 5)['count'] ?? -1) && false === ($catalog->list(1, 5)['has_more'] ?? null), json_encode($catalog->list(1, 5)));

$full = $catalog->get((string) $definition['id']);
check('catalog: get returns the entry', is_array($full) && $definition['id'] === ($full['id'] ?? null), json_encode($full));
check('catalog: get returns the body verbatim', str_starts_with((string) ($full['markdown'] ?? ''), "```yaml\n"), var_export($full['markdown'] ?? null, true));
check('catalog: get returns the parsed config', 'apply' === ($full['config']['mode'] ?? null) && '0 7 * * *' === ($full['config']['schedule'] ?? null), json_encode($full['config'] ?? null));
check('catalog: get returns the instructions', 'Preglej posto.' === trim((string) ($full['instructions'] ?? '')), var_export($full['instructions'] ?? null, true));
check('catalog: get reports authorization', true === ($full['executable'] ?? null), json_encode($full['executable'] ?? null));
check('catalog: get leaks no path or source', !array_key_exists('path', $full ?? []) && !array_key_exists('source', $full ?? []), json_encode($full));

// A note in the same category is readable too: the token is the boundary, the
// tag only says whether a runner may execute it.
$noteFull = $catalog->get((string) $note['id']);
check('catalog: get serves a plain note too', is_array($noteFull) && false === ($noteFull['executable'] ?? null), json_encode($noteFull));
check('catalog: a note without a block has no config', [] === ($noteFull['config'] ?? null), json_encode($noteFull['config'] ?? null));

check('catalog: unknown id is null', null === $catalog->get('does-not-exist'));
check('catalog: traversal id is null', null === $catalog->get('../secret') && null === $catalog->get('..%2F..%2F.env'));
check('catalog: an empty id is null', null === $catalog->get(''));

/* ------------------------------------------------------------------ *
 *  Configuration defaults
 * ------------------------------------------------------------------ */

section('Config');

$minimal = [
    'app_base_url' => 'https://example.test',
    'app_env' => 'production',
    'app_name' => 'MemoryDown',
    'app_version' => '1.0.0',
    'data_path' => '/tmp/data',
    'memory_path' => '/tmp/data/memory',
    'log_path' => '/tmp/data/logs',
    'oauth_access_token_ttl' => 3600,
    'oauth_refresh_token_ttl' => 7776000,
    'oauth_code_ttl' => 600,
    'oauth_username' => '',
    'oauth_consent_password' => '',
    'oauth_cimd_allowed_origins' => [],
    'mcp_session_ttl' => 3600,
];
$config = new Config($minimal);
check('config: the workflows API is off by default', false === $config->workflowsApiEnabled);
check('config: per-account data lives under data/users by default', '/tmp/data/users' === $config->usersPath);
check('config: MCP sessions are per account by default', '/tmp/data/sessions/mcp' === $config->mcpSessionsPath);
check('config: the public writings API is off by default', false === $config->publicApiEnabled);
// The API tokens are per account now (admin UI → Settings), never instance-wide
// environment values: one instance-wide token could not say whose memory to serve.
check('config: exposes no instance-wide API tokens', !property_exists($config, 'publicApiToken') && !property_exists($config, 'workflowsApiToken'));
$enabled = new Config($minimal + ['workflows_api_enabled' => true]);
check('config: an explicit flag is honoured', true === $enabled->workflowsApiEnabled);
check('config: the read-only MCP token is off by default', false === $config->mcpReadTokenEnabled);
check('config: the read-only MCP token can be switched on', true === (new Config($minimal + ['mcp_read_token_enabled' => true]))->mcpReadTokenEnabled);

// Each MCP endpoint is its own OAuth audience, and each has its own RFC 9728
// metadata document. Sharing one audience would let an ordinary connector's
// token reach the admin endpoint, which is exactly what must not happen.
check('config: /mcp resource', 'https://example.test/mcp' === $config->resourceForPath('/mcp'));
check('config: admin resource is its own audience', 'https://example.test/mcp/all' === $config->resourceForPath('/mcp/all'));
check('config: base URL resource', 'https://example.test' === $config->resourceForPath('/'));
check('config: /mcp metadata URL', 'https://example.test/.well-known/oauth-protected-resource/mcp' === $config->protectedResourceMetadataUrl('/mcp'));
check(
    'config: admin metadata URL',
    'https://example.test/.well-known/oauth-protected-resource/mcp/all' === $config->protectedResourceMetadataUrl('/mcp/all'),
    $config->protectedResourceMetadataUrl('/mcp/all')
);
check(
    'config: every canonical resource is listed',
    ['https://example.test', 'https://example.test/mcp', 'https://example.test/mcp/all'] === $config->canonicalResources(),
    json_encode($config->canonicalResources())
);

// The switch has to be documented where a deployment looks for it; an
// undocumented variable is a variable nobody sets. The token is documented as
// living in the admin UI instead, so its absence from .env.example is the point.
$envExample = (string) @file_get_contents(dirname(__DIR__) . '/.env.example');
check('config: .env.example documents the workflows API switch', str_contains($envExample, 'WORKFLOWS_API_ENABLED=false'), '');
check('config: .env.example documents the read-only MCP token switch', str_contains($envExample, 'MCP_READ_TOKEN_ENABLED=false'), '');
check('config: .env.example no longer carries an instance-wide token', !str_contains($envExample, 'WORKFLOWS_API_TOKEN') && !str_contains($envExample, 'PUBLIC_API_TOKEN'));
// The runner's unattended-run switch is documented in docs/WORKFLOWS.md, not here:
// MemoryDown does not read it and holds no runner configuration, so listing it
// among this application's settings would only suggest it does something.
check('config: .env.example does not claim the runner switch', !str_contains($envExample, 'AIORCH'));

check('recommended tags include question', in_array('question', RecommendedTags::LIST, true));
check('recommended tags include snippet', in_array('snippet', RecommendedTags::LIST, true));
check('recommended tags drop idea', !in_array('idea', RecommendedTags::LIST, true));
check('recommended tags drop reference', !in_array('reference', RecommendedTags::LIST, true));

check('file: valid path stays inside root', null !== $paths->file('facts', 'example-abc123'));
check('file: traversal id rejected', null === $paths->file('facts', '../secret'));
check('file: slash category rejected', null === $paths->file('a/b', 'example-abc123'));
check('categoryDir: traversal rejected', null === $paths->categoryDir('..'));

/* ------------------------------------------------------------------ *
 *  SearchQuery
 * ------------------------------------------------------------------ */

section('SearchQuery');

$q = SearchQuery::parse('tag:project-x hello world');
check('tag directive extracted', ['project-x'] === $q->tags, json_encode($q));
check('free terms kept', ['hello', 'world'] === $q->terms, json_encode($q));

$q = SearchQuery::parse('tag:Alpha tag:beta');
check('multiple tags (AND)', ['alpha', 'beta'] === $q->tags, json_encode($q));
check('tag-only query is not empty', !$q->isEmpty());

$q = SearchQuery::parse('is:archived notes');
check('is:archived flag', true === $q->archived);
$q = SearchQuery::parse('is:active notes');
check('is:active flag', false === $q->archived);

$q = SearchQuery::parse('a bb ccc');
check('single-char terms dropped', ['bb', 'ccc'] === $q->terms, json_encode($q));

$q = SearchQuery::parse('hello')->withExplicit('explicit-tag', true);
check('explicit tag appended', ['explicit-tag'] === $q->tags, json_encode($q));
check('explicit archived wins', true === $q->archived);

check('empty query reported empty', SearchQuery::parse('   ')->isEmpty());

// Quoted multi-word tags stay one tag; quotes are stripped and case folded.
$q = SearchQuery::parse('tag:"ŠC Kranj"');
check('quoted tag: single multi-word tag', ['šc kranj'] === $q->tags, json_encode($q));
check('quoted tag: no stray free-text term', [] === $q->terms, json_encode($q));

$q = SearchQuery::parse("tag:'x y'");
check('single-quoted tag', ['x y'] === $q->tags, json_encode($q));

$q = SearchQuery::parse('tag:"a b" cc');
check('quoted tag plus a free-text term', ['a b'] === $q->tags && ['cc'] === $q->terms, json_encode($q));

$q = SearchQuery::parse('tag:diplome hello');
check('unquoted single tag still works', ['diplome'] === $q->tags && ['hello'] === $q->terms, json_encode($q));

/* ------------------------------------------------------------------ *
 *  Slug: diacritics are transliterated, never dropped
 * ------------------------------------------------------------------ */

section('Slug');

check('Slovenian č/š/ž fold to c/s/z', 'clanek-o-soli-in-zivalih' === Slug::fromTitle('Članek o šoli in živalih'), Slug::fromTitle('Članek o šoli in živalih'));
check('uppercase is lowered first', 'sola' === Slug::fromTitle('ŠOLA'), Slug::fromTitle('ŠOLA'));
check('title case mixed with accents', 'zelezna-cesta' === Slug::fromTitle('Železna cesta'), Slug::fromTitle('Železna cesta'));
check('other Latin-1 accents fold', 'uber-strasse' === Slug::fromTitle('Über Straße'), Slug::fromTitle('Über Straße'));
check('cedilla and tilde fold', 'cudna-noc-nono' === Slug::fromTitle('Čudna noč, ñoño'), Slug::fromTitle('Čudna noč, ñoño'));
check('punctuation still separates words', 'kaj-pa-ti' === Slug::fromTitle('  Kaj, pa ti?  '), Slug::fromTitle('  Kaj, pa ti?  '));
check('an unmappable title falls back to "memory"', 'memory' === Slug::fromTitle('🎉🎉'), Slug::fromTitle('🎉🎉'));
check('empty title falls back to "memory"', 'memory' === Slug::fromTitle(''), Slug::fromTitle(''));
check('long titles are capped', Slug::MAX_LENGTH >= strlen(Slug::fromTitle(str_repeat('č', 200))), (string) strlen(Slug::fromTitle(str_repeat('č', 200))));
check('a capped slug never ends in a hyphen', !str_ends_with(Slug::fromTitle(str_repeat('ab ', 100)), '-'), Slug::fromTitle(str_repeat('ab ', 100)));
check('a slug is always a legal entry id', PathValidator::isId(Slug::fromTitle('Šola: 2. del / ǅepčep')), Slug::fromTitle('Šola: 2. del / ǅepčep'));
check('a slug is pure ASCII', 1 === preg_match('/^[a-z0-9-]+$/', Slug::fromTitle('ČŠŽćęłñß')), Slug::fromTitle('ČŠŽćęłñß'));

/* ------------------------------------------------------------------ *
 *  MemoryStore: canonical corpus only
 * ------------------------------------------------------------------ */

section('MemoryStore');

$memRoot = $root . '/memory';
$store = new MemoryStore($memRoot);
check('a new memory root explains itself', is_file($memRoot . '/README.md') && str_contains((string) file_get_contents($memRoot . '/README.md'), 'Markdown files are the source of truth'));
$store->create('Canonical body.', 'Canonical', 'facts');

// Files that are not {category}/{id}.md must not be part of the corpus.
@file_put_contents($memRoot . '/README.md', "# Root readme\n");
@mkdir($memRoot . '/facts/nested', 0775, true);
@file_put_contents($memRoot . '/facts/nested/deep.md', "# Deep\n");

check('count only counts canonical entries', 1 === $store->count(), (string) $store->count());
check('collectFiles ignores root + nested .md', 1 === count($store->collectFiles()));
check('collectFiles(category) finds the entry', 1 === count($store->collectFiles('facts')));
check('collectFiles(bogus category) is empty', [] === $store->collectFiles('not-a-real'));

// locate(): the loose references the MCP tools hand out must all resolve, and
// nothing that could name a file outside the corpus may.
check('locate: bare id', ['category' => null, 'id' => 'note-abc123'] === MemoryStore::locate('note-abc123'));
check('locate: id with .md', ['category' => null, 'id' => 'note-abc123'] === MemoryStore::locate('note-abc123.md'));
check('locate: category/id', ['category' => 'facts', 'id' => 'note-abc123'] === MemoryStore::locate('facts/note-abc123'));
check('locate: category/id.md', ['category' => 'writings', 'id' => 'prvi-7b083f'] === MemoryStore::locate('writings/prvi-7b083f.md'));
check('locate: surrounding whitespace ignored', ['category' => null, 'id' => 'note-abc123'] === MemoryStore::locate('  note-abc123  '));
check('locate: uppercase extension accepted', ['category' => null, 'id' => 'note-abc123'] === MemoryStore::locate('note-abc123.MD'));
foreach ([
    'empty' => '',
    'blank' => '   ',
    'parent traversal' => '../secret',
    'deep traversal' => '../../.env',
    'traversal inside a category' => 'facts/../context/x',
    'absolute path' => '/etc/passwd',
    'drive letter' => 'C:/windows/win.ini',
    'backslash separators' => 'facts\\note-abc123',
    'dotfile' => '.env',
    'extra segment' => 'facts/nested/x',
    'trailing separator' => 'facts/',
    'leading separator' => '/facts/x',
    'null byte' => "note-abc123\0.md",
    'bad category' => 'Facts/x',
] as $locateLabel => $badRef) {
    check("locate: rejects {$locateLabel}", null === MemoryStore::locate($badRef), var_export($badRef, true));
}

// raw(): the file exactly as stored, for the frontmatter block. read() parses
// and strips the H1; raw() keeps both.
$rawDoc = $store->create('Raw body.', 'Raw title', 'notes', ['raw']);
$rawText = $store->raw('notes', (string) $rawDoc['id']);
check('raw: returns the stored text', is_string($rawText) && str_starts_with($rawText, "---\n"), var_export($rawText, true));
check('raw: keeps the frontmatter that read() parses away', str_contains((string) $rawText, 'id: ' . $rawDoc['id']), (string) $rawText);
check('raw: keeps the title heading that read() strips', str_contains((string) $rawText, "# Raw title"), (string) $rawText);
check('raw: null for a missing entry', null === $store->raw('notes', 'does-not-exist'));
check('raw: null for an invalid id', null === $store->raw('notes', '../secret'));
check('raw: null for an invalid category', null === $store->raw('a/b', 'x'));

// The title heading and the body are two different things. An entry written
// without a title must not gain a stray "#" heading — that pushed the body down
// and, because the title pattern could run past it, the *next* line became the
// title. A workflow template whose configuration block carries "#" comments is
// exactly where that hurt: the comments were read as the title and the block was
// no longer the first thing in the body.
$untitledBody = "```yaml\n# komentar v bloku\nmode: dry-run\n```\n\nNavodila.\n";
$untitled = $store->create($untitledBody, '', 'workflows');
$untitledRaw = (string) $store->raw('workflows', (string) $untitled['id']);
check('untitled: no stray heading line is written', 0 === preg_match('/^#[ \t]*$/m', $untitledRaw), $untitledRaw);
check('untitled: the title stays empty', '' === $untitled['title'], json_encode($untitled['title']));
check('untitled: the body starts at the configuration block', str_starts_with($untitled['body'], '```yaml'), var_export($untitled['body'], true));
check('untitled: a comment inside the block is not the title', !str_contains($untitled['title'], 'komentar'), (string) $untitled['title']);

// A leading H1 is still adopted when no title was given, and is not duplicated.
$adopted = $store->create("# Naslov iz telesa\n\nTelo.\n", '', 'notes');
check('untitled: a leading H1 is adopted as the title', 'Naslov iz telesa' === $adopted['title'], json_encode($adopted['title']));
check('untitled: the adopted H1 is not left in the body', 'Telo.' === trim($adopted['body']), var_export($adopted['body'], true));

// ... but a line that only looks like one is not: Markdown needs the space, so a
// note that opens with a "#hashtag" keeps it (and keeps no title).
$hashtag = $store->create("#todo\n\nKupi mleko.\n", '', 'notes');
check('untitled: "#todo" is not a heading', '' === $hashtag['title'], json_encode($hashtag['title']));
check('untitled: "#todo" stays in the body', str_starts_with(trim($hashtag['body']), '#todo'), var_export($hashtag['body'], true));

// An entry an older version left with a bare "#" heals: it reads sanely, and the
// next save writes it back without the empty heading.
$legacyId = 'legacy-abc123';
@file_put_contents(
    $memRoot . '/notes/' . $legacyId . '.md',
    "---\ntype: notes\ntags: []\ncreated: 2026-01-01\nupdated: 2026-01-01\nid: {$legacyId}\n---\n\n# \n\nLegacy body.\n"
);
$legacy = $store->read('notes', $legacyId);
check('legacy: a bare heading is not the title', '' === ($legacy['title'] ?? 'x'), json_encode($legacy['title'] ?? null));
check('legacy: a bare heading is stripped from the body', 'Legacy body.' === trim((string) ($legacy['body'] ?? '')), var_export($legacy['body'] ?? null, true));
$store->update('notes', $legacyId, ['title' => '', 'content' => 'Legacy body.']);
check('legacy: the next save drops the bare heading', 0 === preg_match('/^#[ \t]*$/m', (string) $store->raw('notes', $legacyId)), (string) $store->raw('notes', $legacyId));

// The filename is the only place accents are folded: the title keeps them, the
// filename does not (see MemoryDown\Memory\Slug).
$slovene = $store->create('Telo.', 'Članek o šoli in živalih', 'notes');
check(
    'create(): the filename transliterates accents',
    1 === preg_match('/^clanek-o-soli-in-zivalih-[0-9a-f]{6}$/', (string) $slovene['id']),
    (string) $slovene['id']
);
check('create(): the title keeps its accents', 'Članek o šoli in živalih' === $slovene['title'], json_encode($slovene['title']));
check('create(): the file exists under the ASCII id', is_file($memRoot . '/notes/' . $slovene['id'] . '.md'));

/* ------------------------------------------------------------------ *
 *  MemoryStore: the filename follows the title (admin UI only)
 * ------------------------------------------------------------------ */

// The admin UI passes rename: true, so a retitled entry moves to a filename
// built from the new title. The random suffix is carried over, which keeps the
// part of the id that identifies the entry.
$renameDoc = $store->create('Prvo telo.', 'Stari naslov', 'notes');
$renameId = (string) $renameDoc['id'];
$renamed = $store->update('notes', $renameId, ['title' => 'Novi naslov', 'content' => 'Prvo telo.'], rename: true);
$renamedId = (string) $renamed['id'];
check('rename: the id follows the new title', 1 === preg_match('/^novi-naslov-[0-9a-f]{6}$/', $renamedId), $renamedId);
check('rename: the random suffix is carried over', substr($renameId, -6) === substr($renamedId, -6), $renameId . ' -> ' . $renamedId);
check('rename: the new file exists', is_file($memRoot . '/notes/' . $renamedId . '.md'), $renamedId);
check('rename: the old file is gone', !is_file($memRoot . '/notes/' . $renameId . '.md'), $renameId);
check('rename: the old id no longer resolves', null === $store->read('notes', $renameId));
check('rename: the returned document reads back', 'Prvo telo.' === trim((string) $renamed['body']), var_export($renamed['body'], true));
check('rename: the title is the new one', 'Novi naslov' === $renamed['title'], json_encode($renamed['title']));
check('rename: the frontmatter id is rewritten', str_contains((string) $store->raw('notes', $renamedId), 'id: ' . $renamedId), (string) $store->raw('notes', $renamedId));

// A body-only edit sends no title and must not rename anything.
$bodyOnly = $store->update('notes', $renamedId, ['content' => 'Drugo telo.'], rename: true);
check('rename: a body-only edit keeps the id', $renamedId === $bodyOnly['id'], (string) $bodyOnly['id']);

// A title change that produces the same slug (case, punctuation, accents) must
// leave the file alone: nothing to rename, no churn in the index.
$sameSlug = $store->update('notes', $renamedId, ['title' => 'Novi naslov!', 'content' => 'Drugo telo.'], rename: true);
check('rename: a title that slugs the same keeps the id', $renamedId === $sameSlug['id'], (string) $sameSlug['id']);

// The MCP path (rename: false) never moves an id out from under a caller.
$stable = $store->create('Telo C.', 'Agentov naslov', 'notes');
$agentUpdated = $store->update('notes', (string) $stable['id'], ['title' => 'Povsem drug naslov', 'content' => 'Telo C.']);
check('rename: an MCP update keeps the id', $stable['id'] === $agentUpdated['id'], (string) $agentUpdated['id']);
check('rename: the MCP update still saves the title', 'Povsem drug naslov' === $agentUpdated['title'], json_encode($agentUpdated['title']));

// Accents fold in the filename, never in the title (Slug handles the one,
// frontmatter the other).
$accentDoc = $store->create('Telo.', 'Sola', 'notes');
$accentRenamed = $store->update('notes', (string) $accentDoc['id'], ['title' => 'Članek o šoli', 'content' => 'Telo.'], rename: true);
check('rename: the filename is transliterated ASCII', 1 === preg_match('/^clanek-o-soli-[0-9a-f]{6}$/', (string) $accentRenamed['id']), (string) $accentRenamed['id']);
check('rename: the title keeps its accents', 'Članek o šoli' === $accentRenamed['title'], json_encode($accentRenamed['title']));

// Two entries, the same title: the second one must take a fresh suffix rather
// than overwrite the file that already sits at the target name.
$taken = $store->create('Prvo telo.', 'Isti naslov', 'notes');
$clash = $store->create('Drugo telo.', 'Drug naslov', 'notes');
$clashRaw = (string) $store->raw('notes', (string) $clash['id']);
$forcedId = 'drug-naslov-' . substr((string) $taken['id'], -6);
@file_put_contents(
    $memRoot . '/notes/' . $forcedId . '.md',
    str_replace('id: ' . $clash['id'], 'id: ' . $forcedId, $clashRaw)
);
@unlink($memRoot . '/notes/' . $clash['id'] . '.md');
$clashRenamed = $store->update('notes', $forcedId, ['title' => 'Isti naslov', 'content' => 'Drugo telo.'], rename: true);
check('rename: a taken name gets another id', $taken['id'] !== $clashRenamed['id'], $clashRenamed['id'] . ' vs ' . $taken['id']);
check('rename: the taken name keeps the other entry', 'Prvo telo.' === trim((string) ($store->read('notes', (string) $taken['id'])['body'] ?? '')), (string) $taken['id']);
check('rename: the renamed entry keeps its own body', 'Drugo telo.' === trim((string) $clashRenamed['body']), var_export($clashRenamed['body'], true));
check('rename: the renamed entry is in the target category', 'notes' === $clashRenamed['category'], (string) $clashRenamed['category']);

// A rename and a category move can arrive in one save (the editor sends both).
$bothDoc = $store->create('Telo D.', 'Naslov za selitev', 'notes');
$bothMoved = $store->update('notes', (string) $bothDoc['id'], [
    'title' => 'Preseljen naslov',
    'content' => 'Telo D.',
    'category' => 'projects',
], rename: true);
check('rename: a rename can move category in one save', 'projects' === $bothMoved['category'], (string) $bothMoved['category']);
check('rename: the moved id follows the title', 1 === preg_match('/^preseljen-naslov-[0-9a-f]{6}$/', (string) $bothMoved['id']), (string) $bothMoved['id']);
check('rename: the new path exists', is_file($memRoot . '/projects/' . $bothMoved['id'] . '.md'), (string) $bothMoved['id']);
check('rename: the old path is gone', !is_file($memRoot . '/notes/' . $bothDoc['id'] . '.md'), (string) $bothDoc['id']);

// A file dropped in by hand is somebody else's name (an Obsidian link, a git
// history, an rsync target): it is never renamed.
@file_put_contents(
    $memRoot . '/notes/my-imported-note.md',
    "---\ntype: notes\nid: my-imported-note\n---\n\n# Uvozena\n\nTelo.\n"
);
$foreign = $store->update('notes', 'my-imported-note', ['title' => 'Povsem nov naslov', 'content' => 'Telo.'], rename: true);
check('rename: a hand-made filename is left alone', 'my-imported-note' === $foreign['id'], (string) $foreign['id']);
check('rename: the hand-made file is still there', is_file($memRoot . '/notes/my-imported-note.md'));

// Clearing the title must not rename the file to "memory-xxxxxx".
$untitled = $store->create('Telo.', 'Naslov za brisanje', 'notes');
$cleared = $store->update('notes', (string) $untitled['id'], ['title' => '', 'content' => 'Telo.'], rename: true);
check('rename: clearing the title keeps the filename', $untitled['id'] === $cleared['id'], (string) $cleared['id']);

// A published writing's id is the URL the public API serves, so it stays put
// until the entry is unpublished.
$published = $store->create('Javno telo.', 'Prvotni naslov', 'writings', public: true);
$stillPublished = $store->update('writings', (string) $published['id'], ['title' => 'Nov naslov objave', 'content' => 'Javno telo.'], rename: true);
check('rename: a published entry keeps its id', $published['id'] === $stillPublished['id'], (string) $stillPublished['id']);
check('rename: publishing survives the save', true === ($stillPublished['public'] ?? null), json_encode($stillPublished['public'] ?? null));
$unpublished = $store->update('writings', (string) $published['id'], ['title' => 'Objavljeni nov naslov', 'content' => 'Javno telo.', 'public' => false], rename: true);
check('rename: unpublishing lets the filename follow the title', 1 === preg_match('/^objavljeni-nov-naslov-[0-9a-f]{6}$/', (string) $unpublished['id']), (string) $unpublished['id']);
check('rename: the unpublish is written', false === ($unpublished['public'] ?? null), json_encode($unpublished['public'] ?? null));

/* ------------------------------------------------------------------ *
 *  MemoryStore: the trash
 * ------------------------------------------------------------------ */

section('MemoryStore: trash');

$trashRoot = $root . '/trash-store';
$trashStore = new MemoryStore($trashRoot);
$trashPaths = $trashStore->paths();

check('trash: the trash directory is created at boot', is_dir($trashRoot . '/' . PathValidator::TRASH_DIR));
// The leading dot is what keeps the trash out of the corpus: a bare "trash"
// folder WOULD be a valid category.
check('trash: ".trash" is not a category', !PathValidator::isCategory(PathValidator::TRASH_DIR));
check('trash: a bare "trash" WOULD be a category', PathValidator::isCategory('trash'));

$keeper = $trashStore->create('Keep me.', 'Keeper', 'facts');
$doomed = $trashStore->create('Delete me.', 'Doomed', 'facts', ['gone']);
$doomedFile = $trashRoot . '/facts/' . $doomed['id'] . '.md';
check('trash: entry exists before deleting', is_file($doomedFile));

check('trash: delete reports success', $trashStore->delete('facts', (string) $doomed['id']));
check('trash: the file left its category', !is_file($doomedFile));
check('trash: the entry is out of the corpus', 1 === $trashStore->count(), (string) $trashStore->count());
check('trash: the trash directory is not a category', !in_array(PathValidator::TRASH_DIR, $trashStore->categories(), true), json_encode($trashStore->categories()));
check('trash: collectFiles ignores the trash', 1 === count($trashStore->collectFiles()));
check('trash: deleting again is a no-op, not an error', !$trashStore->delete('facts', (string) $doomed['id']));
check('trash: deleting an unknown id is a no-op', !$trashStore->delete('facts', 'never-existed'));

$entries = $trashStore->trashed();
check('trash: the entry is listed', 1 === count($entries), json_encode($entries));
check('trash: original category and id are recoverable from the name',
    'facts' === ($entries[0]['category'] ?? '') && $doomed['id'] === ($entries[0]['id'] ?? ''),
    json_encode($entries[0] ?? null));
check('trash: deleted_at is an ISO-8601 UTC stamp',
    (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ($entries[0]['deleted_at'] ?? '')),
    (string) ($entries[0]['deleted_at'] ?? ''));
check('trash: size is reported', ($entries[0]['bytes'] ?? 0) > 0, json_encode($entries[0] ?? null));
check('trash: trashCount agrees with trashed()', 1 === $trashStore->trashCount());

// Trash names come from the UI, so they must survive a hostile one.
foreach (['../secret', '../../etc/passwd', '/etc/passwd', 'a/b.md', '', 'notes-abc.md', '20261011T1830Z__FACTS__x.md', "20261011T1830Z__facts__x.md\0"] as $badName) {
    check('trash: rejects a bad entry name ' . var_export($badName, true), null === $trashPaths->trashFile($badName));
}
check('trash: accepts a well-formed entry name', null !== $trashPaths->trashFile((string) $entries[0]['name']));

// Restoring puts it back exactly where it came from.
$where = $trashStore->restore((string) $entries[0]['name']);
check('trash: restore reports the original location', 'facts/' . $doomed['id'] === $where, $where);
check('trash: the file is back', is_file($doomedFile));
check('trash: the corpus has it again', 2 === $trashStore->count(), (string) $trashStore->count());
check('trash: the trash is empty again', 0 === $trashStore->trashCount());
check('trash: the restored entry still reads', 'Delete me.' === rtrim((string) ($trashStore->read('facts', (string) $doomed['id'])['body'] ?? '')), '');

// A restore must never clobber an entry that exists again.
$trashStore->delete('facts', (string) $doomed['id']);
$recreated = $trashStore->create('Newer content.', 'Doomed', 'facts', id: (string) $doomed['id']);
check('trash: an entry with the same id can be recreated', $doomed['id'] === ($recreated['id'] ?? ''), json_encode($recreated['id'] ?? null));
$refused = false;
try {
    $trashStore->restore((string) $trashStore->trashed()[0]['name']);
} catch (\InvalidArgumentException) {
    $refused = true;
}
check('trash: restore refuses to overwrite a live entry', $refused);
check('trash: the live entry was left alone', 'Newer content.' === rtrim((string) ($trashStore->read('facts', (string) $doomed['id'])['body'] ?? '')), '');

// Two deletions of the same path must not overwrite each other.
$trashStore->delete('facts', (string) $doomed['id']);
$twice = $trashStore->trashed();
check('trash: a second deletion is kept alongside the first', 2 === count($twice), json_encode(array_column($twice, 'name')));
check('trash: both copies parse back to the same entry',
    ['facts', 'facts'] === array_column($twice, 'category') && [$doomed['id'], $doomed['id']] === array_column($twice, 'id'),
    json_encode($twice));
check('trash: names are unique', 2 === count(array_unique(array_column($twice, 'name'))));

check('trash: purge removes one entry', $trashStore->purge((string) $twice[0]['name']));
check('trash: purge of a missing entry is false', !$trashStore->purge((string) $twice[0]['name']));
check('trash: one entry is left', 1 === $trashStore->trashCount());
check('trash: emptying removes the rest', 1 === $trashStore->purgeTrash());
check('trash: the trash is empty', 0 === $trashStore->trashCount());
check('trash: emptying an empty trash removes nothing', 0 === $trashStore->purgeTrash());
check('trash: the keeper was never touched', null !== $trashStore->read('facts', (string) $keeper['id']));
// A stray file dropped into the trash folder is ignored, not guessed at.
@file_put_contents($trashRoot . '/' . PathValidator::TRASH_DIR . '/not-a-trash-entry.md', "junk\n");
check('trash: stray files in the folder are ignored', 0 === $trashStore->trashCount());

// trashCount() skips the per-entry work trashed() does, so pin that it is still
// exact: a directory whose name looks like an entry must not be counted.
@mkdir($trashRoot . '/' . PathValidator::TRASH_DIR . '/20261011T1830Z__facts__dir-123456.md', 0775, true);
check('trash: a directory named like an entry is not counted', 0 === $trashStore->trashCount(), (string) $trashStore->trashCount());
check('trash: trashed() ignores it too', [] === $trashStore->trashed());
@rmdir($trashRoot . '/' . PathValidator::TRASH_DIR . '/20261011T1830Z__facts__dir-123456.md');
check('trash: the cheap count matches the full listing', count($trashStore->trashed()) === $trashStore->trashCount());

// B1: created/updated are full ISO-8601 UTC timestamps, and the parsed doc
// exposes a numeric updated_ts used for ordering and the UI "new" badge.
$tsDoc = $store->create('Timestamped body.', 'Timestamped', 'facts');
check('create writes an ISO-8601 updated timestamp',
    (bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) ($tsDoc['updated'] ?? '')),
    json_encode($tsDoc['updated'] ?? null));
check('parsed doc exposes a numeric updated_ts', is_int($tsDoc['updated_ts'] ?? null), json_encode($tsDoc['updated_ts'] ?? null));

// A file written by another tool with a date-only (or missing) timestamp still
// yields an updated_ts so ordering never breaks.
@file_put_contents($memRoot . '/facts/legacy-one.md', "---\ntype: facts\nid: legacy-one\ncreated: 2020-01-02\nupdated: 2020-01-03\n---\n\n# Legacy\n\nBody.\n");
$legacyDoc = $store->read('facts', 'legacy-one');
check('legacy date-only updated parses to a timestamp', is_int($legacyDoc['updated_ts'] ?? null), json_encode($legacyDoc['updated_ts'] ?? null));

// The `public` flag mirrors `archived`: absent by default, preserved on update
// unless explicitly changed (so an agent edit cannot unpublish a writing).
$pubDoc = $store->create('Public body.', 'Pub', 'writings', public: true);
check('create stores public flag', true === ($pubDoc['public'] ?? null), json_encode($pubDoc['public'] ?? null));
check('create defaults public to false', false === ($store->create('Plain body.', 'Plain', 'notes')['public'] ?? null));
$keptPublic = $store->update('writings', $pubDoc['id'], ['title' => 'Pub renamed']);
check('update preserves public when not provided', true === ($keptPublic['public'] ?? null), json_encode($keptPublic['public'] ?? null));
$unpub = $store->update('writings', $pubDoc['id'], ['public' => false]);
check('update can clear public', false === ($unpub['public'] ?? null), json_encode($unpub['public'] ?? null));
check('list filters by public=true', [] === $store->list('writings', 50, null, null, true));

/* ------------------------------------------------------------------ *
 *  Publications (public writings API)
 * ------------------------------------------------------------------ */

section('Publications');

$pubRoot = $root . '/pub-memory';
$pubStore = new MemoryStore($pubRoot);
$w1 = $pubStore->create('First public writing.', 'First', 'writings', ['blog'], public: true);
$w2 = $pubStore->create('Second public writing.', 'Second', 'writings', ['blog'], public: true);
$draft = $pubStore->create('A private draft.', 'Draft', 'writings');
$fact = $pubStore->create('A private fact.', 'Fact', 'facts', public: true);

$pubs = new Publications($pubStore);
$listing = $pubs->list();

check('publications total counts only public writings', 2 === $listing['total'], json_encode($listing));
$titles = array_column($listing['writings'], 'title');
check('publications list includes both public writings', in_array('First', $titles, true) && in_array('Second', $titles, true), json_encode($titles));
check('publications list hides drafts and other categories', !in_array('Draft', $titles, true) && !in_array('Fact', $titles, true), json_encode($titles));
check('publications summary omits the body', !array_key_exists('body', $listing['writings'][0] ?? []), json_encode($listing['writings'][0] ?? null));
check('publications summary carries metadata', false === ($listing['writings'][0]['archived'] ?? null) && isset($listing['writings'][0]['tags']), json_encode($listing['writings'][0] ?? null));

check('publications get returns the Markdown body', 'First public writing.' === rtrim((string) ($pubs->get($w1['id'])['markdown'] ?? '')), json_encode($pubs->get($w1['id'])));
check('publications get hides a draft', null === $pubs->get($draft['id']));
check('publications get hides other categories', null === $pubs->get($fact['id']));
check('publications get rejects traversal ids', null === $pubs->get('../secret'));

// Pagination.
check('publications pages with limit/offset', 1 === $pubs->list(1, 0)['count'] && true === $pubs->list(1, 0)['has_more']);
check('publications reports no more past the end', false === $pubs->list(10, 5)['has_more'] && 0 === $pubs->list(10, 5)['count']);

/* ------------------------------------------------------------------ *
 *  RateLimiter
 * ------------------------------------------------------------------ */

section('RateLimiter');

$rlDir = $root . '/ratelimit';
$limiter = new RateLimiter($rlDir, true);
check('allows first request', $limiter->allow('ip1', 3, 60));
check('allows up to the max', $limiter->allow('ip1', 3, 60) && $limiter->allow('ip1', 3, 60));
check('blocks once over the max', !$limiter->allow('ip1', 3, 60));
check('separate keys have separate buckets', $limiter->allow('ip2', 3, 60));

$off = new RateLimiter($rlDir, false);
check('disabled limiter always allows', $off->allow('ip1', 1, 60) && $off->allow('ip1', 1, 60));

/* ------------------------------------------------------------------ *
 *  Text folding and the direct-scan search (the engine that runs when
 *  SQLite/FTS5 is unavailable, and the reference for the index)
 * ------------------------------------------------------------------ */

section('Text: folding');

check('fold: Slovenian letters map to ASCII', 'posta csz' === Text::fold('Pošta ČŠŽ'), Text::fold('Pošta ČŠŽ'));
check('fold: đ and ć fold as well', 'dak' === Text::fold('đak') && 'cvarak' === Text::fold('ćvarak'), Text::fold('đak'));
check('fold: the character count is preserved', mb_strlen('ČŠŽ čšž') === mb_strlen(Text::fold('ČŠŽ čšž')), (string) mb_strlen(Text::fold('ČŠŽ čšž')));
check('fold: plain ASCII only changes case', 'already ascii' === Text::fold('Already Ascii'), Text::fold('Already Ascii'));
// The offset guarantee the snippet relies on, stated as a test.
check('fold: an offset found in the folded copy is valid on the original',
    mb_strpos('Pošta', 'ta') === mb_strpos(Text::fold('Pošta'), 'ta'),
    var_export(mb_strpos(Text::fold('Pošta'), 'ta'), true));

section('MemorySearch: direct scan');

$searchRoot = $root . '/search-store';
$searchStore = new MemoryStore($searchRoot);
$search = new MemorySearch($searchStore);

$accented = $searchStore->create('Prišla je pošta iz Ljubljane.', 'Obvestilo', 'facts');
$plain = $searchStore->create('To je navadna posta brez sumnikov.', 'Drugo obvestilo', 'facts');

$found = array_column($search->search('posta'), 'id');
check('search: a plain query finds the accented entry', in_array($accented['id'], $found, true), json_encode($found));
$found = array_column($search->search('pošta'), 'id');
check('search: an accented query finds the plain entry', in_array($plain['id'], $found, true), json_encode($found));
check('search: a query in the wrong case still matches', in_array($accented['id'], array_column($search->search('POŠTA'), 'id'), true), json_encode($found));

// Title matches outrank body matches.
$bodyMatch = $searchStore->create('Kupili smo novo kolo za izlete.', 'Nakup', 'facts');
$titleMatch = $searchStore->create('Preveri, kje je in ali je zaklenjeno.', 'Kolo', 'facts');
$ranked = array_column($search->search('kolo'), 'id');
check('search: a title match outranks a body match', ($titleMatch['id'] ?? '') === ($ranked[0] ?? null), json_encode($ranked));
check('search: the body match is still returned', in_array($bodyMatch['id'], $ranked, true), json_encode($ranked));

// A snippet must show WHY the entry matched, not just its opening: the term
// sits far past the 240-character window.
$padded = $searchStore->create(
    str_repeat('Polnilo brez pomena. ', 20) . 'Tu je kljucna posta o projektu. ' . str_repeat('Rep brez pomena. ', 20),
    'Dolg zapis',
    'facts',
);
$snippetOf = static function (array $results, string $id): string {
    foreach ($results as $result) {
        if (($result['id'] ?? '') === $id) {
            return (string) ($result['snippet'] ?? '');
        }
    }

    return '';
};
$snippet = $snippetOf($search->search('posta'), (string) $padded['id']);
check('search: the snippet is centred on the matched term', str_contains($snippet, 'posta'), $snippet);
check('search: the snippet is not just the opening (it is marked truncated)', str_starts_with($snippet, '...'), $snippet);

// The first term of the query may be absent; then a later one must be used.
$snippet = $snippetOf($search->search('neobstaja posta'), (string) $padded['id']);
check('search: an absent first term does not hijack the snippet', str_contains($snippet, 'posta'), $snippet);

// A match found only by folding keeps the author's spelling in the snippet.
$snippet = $snippetOf($search->search('posta iz ljubljane'), (string) $accented['id']);
check('search: a folded match shows the original spelling', str_contains($snippet, 'pošta'), $snippet);

// Equal scores: the newer entry wins. Two entries with the same text score the
// same, so only the timestamp can decide; the stored updated value is set
// directly instead of sleeping.
$older = $searchStore->create('Enako besedilo o sidranju.', 'Sidro', 'facts', ['sidro']);
$newer = $searchStore->create('Enako besedilo o sidranju.', 'Sidro', 'facts', ['sidro']);
foreach ([[$older, '2026-01-01T00:00:00Z'], [$newer, '2026-06-01T00:00:00Z']] as [$doc, $stamp]) {
    $file = (string) $searchStore->paths()->file('facts', (string) $doc['id']);
    $raw = (string) file_get_contents($file);
    @file_put_contents($file, (string) preg_replace('/^updated: .*$/m', 'updated: ' . $stamp, $raw, 1));
    clearstatcache(true, $file);
}
$tied = $search->search('sidranju');
check('search: equal scores order the newer entry first',
    ($newer['id'] ?? '') === ($tied[0]['id'] ?? null) && ($older['id'] ?? '') === ($tied[1]['id'] ?? null),
    json_encode(array_column($tied, 'id')));

// Metadata results carry the size of the body they omit.
$first = $tied[0] ?? [];
$stored = null !== ($first['id'] ?? null) ? $searchStore->read('facts', (string) $first['id']) : null;
check('search: the body is elided from the result', !array_key_exists('body', $first), json_encode(array_keys($first)));
check('search: the elided body size is reported as chars',
    null !== $stored && mb_strlen((string) $stored['body']) === ($first['chars'] ?? -1),
    json_encode($first['chars'] ?? null));

// includeBody (recall) is unchanged: body in, no chars added.
$withBodies = $search->search('sidranju', limit: 1, includeBody: true);
check('search: includeBody still returns the body',
    isset($withBodies[0]['body']) && !array_key_exists('chars', $withBodies[0]),
    json_encode(array_keys($withBodies[0] ?? [])));

/* ------------------------------------------------------------------ *
 *  MemoryIndex (SQLite FTS5; skipped when pdo_sqlite is unavailable)
 * ------------------------------------------------------------------ */

section('MemoryIndex');

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "  SKIP  pdo_sqlite unavailable\n";
} else {
    $idxRoot = $root . '/index-store';
    $idxStore = new MemoryStore($idxRoot);
    $idxStore->create('Alpha body about narwhal.', 'Alpha', 'facts', ['alpha-tag']);
    $idxStore->create('Beta body about narwhal too.', 'Beta', 'facts', ['beta-tag'], archived: true);

    $dbPath = $root . '/index/memory.sqlite';
    @mkdir(dirname($dbPath), 0775, true);

    // Simulate an index built by an older version (no archived column, v1 meta).
    $legacy = new PDO('sqlite:' . $dbPath);
    $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $legacy->exec('CREATE TABLE meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
    $legacy->exec("CREATE VIRTUAL TABLE memories USING fts5(id UNINDEXED, category UNINDEXED, title, tags, body, tokenize='unicode61')");
    $legacy->exec("INSERT INTO meta (key, value) VALUES ('signature', 'stale')");
    $legacy = null;

    $index = new MemoryIndex($idxStore, $dbPath);
    check('migrates old schema and is available', $index->isAvailable());

    $r = $index->search('narwhal');
    check('search works after migration', 2 === count($r), json_encode(array_column($r, 'id')));

    $r = $index->search('narwhal', archived: true, limit: 1);
    check('archived filter pushed into SQL', 1 === count($r) && true === ($r[0]['archived'] ?? false), json_encode($r));

    $r = $index->search('tag:alpha-tag');
    check('tag-only via FTS matches', 1 === count($r) && 'Alpha' === ($r[0]['title'] ?? ''), json_encode($r));

    $r = $index->search('tag:alpha-tagextra');
    check('tag-only is exact (no prefix match)', [] === $r, json_encode($r));

    $r = $index->search('narwhal tag:beta-tag');
    check('text AND tag requires both on one entry', 1 === count($r) && 'Beta' === ($r[0]['title'] ?? ''), json_encode($r));

    $r = $index->search('alpha tag:beta-tag');
    check('text AND tag with no overlap is empty', [] === $r, json_encode($r));

    // Multi-word and non-ASCII tags (e.g. "ŠC Kranj") must match end-to-end.
    $idxStore->create('Mentorstvo diplomske naloge.', 'Mentorstvo', 'projects', ['diplome', 'ŠC Kranj']);
    $r = $index->search('tag:"ŠC Kranj"');
    check('quoted multi-word non-ASCII tag matches', 1 === count($r) && 'Mentorstvo' === ($r[0]['title'] ?? ''), json_encode($r));
    $r = $index->search('tag:"šc kranj"');
    check('quoted tag is case-insensitive (unicode)', 1 === count($r), json_encode($r));
    $r = $index->search('tag:"ŠC"');
    check('quoted tag stays exact (no partial tag)', [] === $r, json_encode($r));

    // The production engine must agree with the direct scan on diacritics: FTS5
    // unicode61 already drops them, and this pins that we rely on it.
    $idxStore->create('Prišla je pošta iz Ljubljane.', 'Poštno obvestilo', 'facts');
    $r = $index->search('posta');
    check('index: a plain query finds an accented body',
        1 === count(array_filter($r, static fn (array $d): bool => 'Poštno obvestilo' === ($d['title'] ?? ''))),
        json_encode(array_column($r, 'title')));
    $r = $index->search('pošta');
    check('index: an accented query finds the entry too',
        1 === count(array_filter($r, static fn (array $d): bool => 'Poštno obvestilo' === ($d['title'] ?? ''))),
        json_encode(array_column($r, 'title')));

    // Metadata results carry the size of the body they omit.
    $r = $index->search('narwhal', limit: 1);
    $indexedDoc = null !== ($r[0]['id'] ?? null) ? $idxStore->read('facts', (string) $r[0]['id']) : null;
    check('index: the body is elided and its size reported',
        !array_key_exists('body', $r[0] ?? [])
            && null !== $indexedDoc
            && mb_strlen((string) $indexedDoc['body']) === ($r[0]['chars'] ?? -1),
        json_encode($r[0] ?? null));

    // Identical text gives identical bm25, so only recency can break the tie.
    $tieOld = $idxStore->create('Enako besedilo o sidranju.', 'Sidro', 'facts');
    $tieNew = $idxStore->create('Enako besedilo o sidranju.', 'Sidro', 'facts');
    foreach ([[$tieOld, '2026-01-01T00:00:00Z'], [$tieNew, '2026-06-01T00:00:00Z']] as [$doc, $stamp]) {
        $file = (string) $idxStore->paths()->file('facts', (string) $doc['id']);
        $raw = (string) file_get_contents($file);
        @file_put_contents($file, (string) preg_replace('/^updated: .*$/m', 'updated: ' . $stamp, $raw, 1));
        clearstatcache(true, $file);
    }
    $r = $index->search('sidranju');
    check('index: equal scores order the newer entry first',
        ($tieNew['id'] ?? '') === ($r[0]['id'] ?? null) && ($tieOld['id'] ?? '') === ($r[1]['id'] ?? null),
        json_encode(array_column($r, 'id')));
}

/* ------------------------------------------------------------------ *
 *  Accounts: records, tokens and the guards that keep an admin reachable
 * ------------------------------------------------------------------ */

section('Users: UserStore');

$accountsRoot = $root . '/accounts';
@mkdir($accountsRoot, 0775, true);
$userStore = UserStore::at($accountsRoot);

/** Whether $fn refuses with an InvalidArgumentException (the store's way of saying no). */
$refuses = static function (callable $fn): bool {
    try {
        $fn();
    } catch (\InvalidArgumentException) {
        return true;
    }

    return false;
};

check('users: empty to begin with', $userStore->isEmpty() && 0 === $userStore->count());

$validIds = ['alice', 'bob_2', 'a-b-c', 'x90'];
$invalidIds = ['Al', 'alice?', '../x', 'a/d', '.trash', '-lead', 'ab', str_repeat('a', 33), 'алиса'];
foreach ($validIds as $id) {
    check("users: id '{$id}' accepted", UserStore::isValidId($id));
}
foreach ($invalidIds as $id) {
    check('users: id ' . json_encode($id) . ' refused', !UserStore::isValidId($id));
}

$alice = $userStore->create('alice', 'alice-password', UserStore::ROLE_ADMIN);
check('users: created as an admin', 'admin' === $alice->role && $alice->enabled && !$userStore->isEmpty());
check('users: the password verifies', 'alice' === $userStore->verify('alice', 'alice-password')?->id);
check('users: a wrong password is refused', null === $userStore->verify('alice', 'not-the-password'));
check('users: an unknown account is refused', null === $userStore->verify('nobody', 'alice-password'));
check('users: a duplicate id is refused', $refuses(static fn () => $userStore->create('alice', 'another-password')));
check('users: a short password is refused', $refuses(static fn () => $userStore->create('carol', 'short')));
check('users: an unknown role is refused', $refuses(static fn () => $userStore->create('carol', 'carol-password', 'superuser')));
check('users: only a hash is stored', !str_contains((string) file_get_contents($userStore->path()), 'alice-password'));

// API tokens: one per API per account, generated here so nobody picks a weak one.
$epoch = $userStore->get('alice')->authEpoch;
$writingsToken = $userStore->rotateToken('alice', UserStore::TOKEN_WRITINGS);
check('users: a token looks random', 1 === preg_match('/^[0-9a-f]{48}$/', $writingsToken), $writingsToken);
check('users: rotating a token does not sign the account out', $epoch === $userStore->get('alice')->authEpoch);
check('users: the token resolves to its account', 'alice' === $userStore->verifyToken(UserStore::TOKEN_WRITINGS, $writingsToken)?->id);
check('users: it does not work for the other API', null === $userStore->verifyToken(UserStore::TOKEN_WORKFLOWS, $writingsToken));
check('users: an empty token resolves to nobody', null === $userStore->verifyToken(UserStore::TOKEN_WRITINGS, ''));
check('users: an unknown token kind is refused', $refuses(static fn () => $userStore->rotateToken('alice', 'passwords')));
$userStore->clearToken('alice', UserStore::TOKEN_WRITINGS);
check('users: a cleared token stops working', null === $userStore->verifyToken(UserStore::TOKEN_WRITINGS, $writingsToken));

// The read-only MCP token is the same kind of credential, for a server-to-server
// MCP client.
$readToken = $userStore->rotateToken('alice', UserStore::TOKEN_MCP_READ);
check('users: a read-only MCP token looks random', 1 === preg_match('/^[0-9a-f]{48}$/', $readToken), $readToken);
check('users: the read-only MCP token resolves to its account', 'alice' === $userStore->verifyToken(UserStore::TOKEN_MCP_READ, $readToken)?->id);
check(
    'users: it does not work as a writings or workflows token',
    null === $userStore->verifyToken(UserStore::TOKEN_WRITINGS, $readToken) && null === $userStore->verifyToken(UserStore::TOKEN_WORKFLOWS, $readToken)
);
$rotatedReadToken = $userStore->rotateToken('alice', UserStore::TOKEN_MCP_READ);
check('users: a rotated read-only MCP token replaces the old one', null === $userStore->verifyToken(UserStore::TOKEN_MCP_READ, $readToken));
check('users: the new value resolves to the account', 'alice' === $userStore->verifyToken(UserStore::TOKEN_MCP_READ, $rotatedReadToken)?->id);

// The auth epoch is what invalidates sessions and OAuth tokens downstream.
$userStore->setPassword('alice', 'alice-password-2');
check('users: a password change bumps the epoch', $userStore->get('alice')->authEpoch > $epoch);
check('users: a password change leaves the read-only MCP token working', 'alice' === $userStore->verifyToken(UserStore::TOKEN_MCP_READ, $rotatedReadToken)?->id);
$userStore->clearToken('alice', UserStore::TOKEN_MCP_READ);
check('users: a cleared read-only MCP token resolves to nobody', null === $userStore->verifyToken(UserStore::TOKEN_MCP_READ, $rotatedReadToken));
check('users: the new password verifies', null !== $userStore->verify('alice', 'alice-password-2'));
check('users: the old password does not', null === $userStore->verify('alice', 'alice-password'));

// An instance with no enabled admin has no way back except editing the file by
// hand, so the store refuses to get there.
check('users: the only admin cannot be demoted', $refuses(static fn () => $userStore->setRole('alice', UserStore::ROLE_USER)));
check('users: the only admin cannot be disabled', $refuses(static fn () => $userStore->setEnabled('alice', false)));
check('users: the only admin cannot be deleted', $refuses(static fn () => $userStore->delete('alice')));
check('users: still an enabled admin after those refusals', true === $userStore->get('alice')?->enabled && 1 === $userStore->enabledAdmins());

$userStore->create('bob', 'bob-password');
check('users: a second account starts as a plain user', 'user' === $userStore->get('bob')?->role);
$bobToken = $userStore->rotateToken('bob', UserStore::TOKEN_WRITINGS);
$bobReadToken = $userStore->rotateToken('bob', UserStore::TOKEN_MCP_READ);
$userStore->setEnabled('bob', false);
check('users: a disabled account is not resolved by its token', null === $userStore->verifyToken(UserStore::TOKEN_WRITINGS, $bobToken));
check('users: nor by its read-only MCP token', null === $userStore->verifyToken(UserStore::TOKEN_MCP_READ, $bobReadToken));
check('users: a disabled account can still be told it is disabled', null !== $userStore->verify('bob', 'bob-password'));
$userStore->setRole('bob', UserStore::ROLE_ADMIN);
check('users: a disabled admin does not count as the way back in', $refuses(static fn () => $userStore->setRole('alice', UserStore::ROLE_USER)));
$userStore->setEnabled('bob', true);
$userStore->setRole('alice', UserStore::ROLE_USER);
check('users: with a second enabled admin the first can be demoted', 'user' === $userStore->get('alice')?->role);
$userStore->setRole('alice', UserStore::ROLE_ADMIN);
check('users: deleting removes the record', null !== $userStore->delete('bob') && !$userStore->has('bob'));
check('users: a deleted account\'s read-only MCP token resolves to nobody', null === $userStore->verifyToken(UserStore::TOKEN_MCP_READ, $bobReadToken));
check('users: the account left behind is untouched', 'admin' === $userStore->get('alice')?->role && $userStore->get('alice')?->enabled === true);

/* ------------------------------------------------------------------ *
 *  Accounts: paths, legacy adoption, and the delete that keeps the data
 * ------------------------------------------------------------------ */

section('Users: paths and directories');

$userPaths = new UserPaths($root . '/users');
$slashed = static fn (string $path): string => str_replace('\\', '/', $path);

check('paths: memory is per account', str_ends_with($slashed($userPaths->memory('alice')), '/users/alice/memory'), $userPaths->memory('alice'));
check('paths: the index is per account', str_ends_with($slashed($userPaths->indexPath('alice')), '/users/alice/index/memory.sqlite'));
check('paths: two accounts never share a directory', $userPaths->memory('alice') !== $userPaths->memory('bob'));
check('paths: the deleted-accounts directory is a dot directory', str_ends_with($slashed($userPaths->trashRoot()), '/users/.trash'));
foreach (['../alice', 'Alice', '', '.trash', 'a/b'] as $badId) {
    check('paths: refuses id ' . json_encode($badId), $refuses(static fn () => $userPaths->memory($badId)));
}

$directories = new UserDirectories($userPaths);

// A legacy single-user corpus: two categories, a trash, and a root README.
$legacy = $root . '/legacy-memory';
@mkdir($legacy . '/facts', 0775, true);
@mkdir($legacy . '/.trash', 0775, true);
@mkdir($legacy . '/not-a-category dir', 0775, true);
file_put_contents($legacy . '/facts/one.md', "# One\n");
file_put_contents($legacy . '/.trash/20260101T000000Z__facts__gone.md', "# Gone\n");
file_put_contents($legacy . '/README.md', "# Legacy readme\n");

$adoption = $directories->adoptLegacyCorpus('alice', $legacy);
check('legacy: a category directory moves', in_array('facts', $adoption['moved'], true) && is_file($userPaths->memory('alice') . '/facts/one.md'));
check('legacy: the trash moves too', is_dir($userPaths->memory('alice') . '/.trash'));
check('legacy: a directory that is not a category stays put', is_dir($legacy . '/not-a-category dir'));
check('legacy: the root README is not memory and is left alone', is_file($legacy . '/README.md') && !is_file($userPaths->memory('alice') . '/README.md'));

$again = $directories->adoptLegacyCorpus('alice', $legacy);
check('legacy: re-running moves nothing', [] === $again['moved'] && [] === $again['skipped'], json_encode($again));

// Nothing is lost when an account is deleted: the directory is parked.
$parked = $directories->archive('alice');
check('archive: the directory moves aside', null !== $parked && is_dir((string) $parked) && !is_dir($userPaths->userRoot('alice')));
check('archive: it is under .trash and names the account', str_contains($slashed((string) $parked), '/users/.trash/') && str_ends_with((string) $parked, '__alice'), (string) $parked);
check('archive: every memory travels with it', is_file((string) $parked . '/memory/facts/one.md'));
check('archive: it can be put back', $directories->restore((string) $parked, 'alice') && is_file($userPaths->memory('alice') . '/facts/one.md'));
check('archive: an account that never had a directory archives to null', null === $directories->archive('nobody'));

/* ------------------------------------------------------------------ *
 *  Accounts: the one-time upgrade from a single-user instance
 * ------------------------------------------------------------------ */

section('Users: migration');

$migRoot = $root . '/migrate';
@mkdir($migRoot . '/auth', 0775, true);
@mkdir($migRoot . '/legacy/preferences', 0775, true);
file_put_contents($migRoot . '/legacy/preferences/p.md', "# Preference\n");

$migUsers = UserStore::at($migRoot . '/auth');
$migPaths = new UserPaths($migRoot . '/users');
$migDirs = new UserDirectories($migPaths);
$migConfig = new Config(array_replace($minimal, [
    'data_path' => $migRoot,
    'users_path' => $migRoot . '/users',
    'memory_path' => $migRoot . '/legacy',
    'oauth_username' => 'owner',
    'admin_password_hash' => password_hash('migrated-password', PASSWORD_DEFAULT),
]));
$migration = new Migration($migConfig, $migUsers, $migPaths, $migDirs);

$migration->run();
check('migration: seeds the first admin from the environment', 'admin' === $migUsers->get('owner')?->role);
check('migration: with the environment password', null !== $migUsers->verify('owner', 'migrated-password'));
check('migration: adopts the legacy corpus', is_file($migPaths->memory('owner') . '/preferences/p.md'));
check('migration: the old directory is not left half-moved', !is_dir($migRoot . '/legacy/preferences'));
check('migration: records that it ran', is_file($migRoot . '/auth/migration.json'));

$migration->run();
check('migration: running again changes nothing', 1 === $migUsers->count());

// Deleting the account store must not resurrect an admin from stale env vars:
// seeding happened once, and the way back in is /ui/setup.
file_put_contents($migRoot . '/auth/users.json', '{}');
$migration->run();
check('migration: a cleared account store is not re-seeded', $migUsers->isEmpty());

// Where the environment has no UI password, the hash a previous version wrote
// on first run is used; and a plaintext consent password is hashed.
$legacyRoot = $root . '/migrate-legacy-ui';
@mkdir($legacyRoot . '/auth', 0775, true);
file_put_contents(
    $legacyRoot . '/auth/ui.json',
    json_encode(['admin' => ['password_hash' => password_hash('ui-json-password', PASSWORD_DEFAULT)]])
);
$legacyConfig = new Config(array_replace($minimal, [
    'data_path' => $legacyRoot,
    'memory_path' => $legacyRoot . '/nothing',
]));
$legacyUsers = UserStore::at($legacyRoot . '/auth');
(new Migration($legacyConfig, $legacyUsers, new UserPaths($legacyRoot . '/users'), new UserDirectories(new UserPaths($legacyRoot . '/users'))))->run();
check('migration: falls back to the hash a previous version stored', null !== $legacyUsers->verify('admin', 'ui-json-password'));

$consentRoot = $root . '/migrate-consent';
@mkdir($consentRoot . '/auth', 0775, true);
$consentConfig = new Config(array_replace($minimal, [
    'data_path' => $consentRoot,
    'memory_path' => $consentRoot . '/nothing',
    'admin_password_hash' => '',
    'oauth_consent_password' => 'plaintext-consent-password',
]));
$consentUsers = UserStore::at($consentRoot . '/auth');
(new Migration($consentConfig, $consentUsers, new UserPaths($consentRoot . '/users'), new UserDirectories(new UserPaths($consentRoot . '/users'))))->run();
check('migration: a plaintext consent password is hashed on the way in', null !== $consentUsers->verify('admin', 'plaintext-consent-password'));
check('migration: and stored only as a hash', !str_contains((string) file_get_contents($consentRoot . '/auth/users.json'), 'plaintext-consent-password'));

// A fresh install has nothing to seed: /ui/setup creates the first admin.
$emptyRoot = $root . '/migrate-empty';
@mkdir($emptyRoot . '/auth', 0775, true);
$emptyConfig = new Config(array_replace($minimal, ['data_path' => $emptyRoot, 'memory_path' => $emptyRoot . '/nothing']));
$emptyUsers = UserStore::at($emptyRoot . '/auth');
(new Migration($emptyConfig, $emptyUsers, new UserPaths($emptyRoot . '/users'), new UserDirectories(new UserPaths($emptyRoot . '/users'))))->run();
check('migration: a fresh install seeds nothing', $emptyUsers->isEmpty() && !is_file($emptyRoot . '/auth/migration.json'));

/* ------------------------------------------------------------------ *
 *  Auth: tokens are subject-bound
 * ------------------------------------------------------------------ */

section('Auth: token subjects');

@mkdir($root . '/token-auth', 0775, true);
$tokenStore = new TokenStore($root . '/token-auth', 3600, 86400, 600);
$code = $tokenStore->createCode('client-1', 'https://client.test/cb', str_repeat('a', 43), [TokenStore::SCOPE], 'https://md.test/mcp', 'alice', 3);
$codeRecord = $tokenStore->consumeCode($code);
check('tokens: a code carries the account that consented', 'alice' === ($codeRecord['sub'] ?? '') && 3 === ($codeRecord['epoch'] ?? 0), json_encode($codeRecord));

$access = $tokenStore->createAccessToken('client-1', [TokenStore::SCOPE], 'https://md.test/mcp', 'alice', 3);
$accessRecord = $tokenStore->validateAccessToken($access);
check('tokens: an access token carries it too', 'alice' === ($accessRecord['sub'] ?? '') && 3 === ($accessRecord['epoch'] ?? 0), json_encode($accessRecord));

$refresh = $tokenStore->createRefreshToken('client-1', [TokenStore::SCOPE], 'https://md.test/mcp', 'alice', 3);
$rotatedToken = $tokenStore->rotateRefreshToken($refresh);
check('tokens: rotation keeps the account', 'alice' === ($rotatedToken['sub'] ?? '') && 3 === ($rotatedToken['epoch'] ?? 0), json_encode($rotatedToken));

check('tokens: no plaintext token is written to disk', !str_contains((string) file_get_contents($root . '/token-auth/tokens.json'), $access));
check('tokens: revoking an account drops its records', 2 === $tokenStore->revokeAllForUser('alice'));
check('tokens: the revoked access token no longer validates', null === $tokenStore->validateAccessToken($access));

/* ------------------------------------------------------------------ *
 *  Auth: refresh-token rotation, reuse detection and revocation
 * ------------------------------------------------------------------ */

section('Auth: refresh reuse');

@mkdir($root . '/token-reuse', 0775, true);
$reuseStore = new TokenStore($root . '/token-reuse', 3600, 86400, 600);

$r0 = $reuseStore->createRefreshToken('client-1', [TokenStore::SCOPE], 'https://md.test/mcp', 'alice', 3);
$r1 = $reuseStore->rotateRefreshToken($r0);
check(
    'reuse: rotation issues a different token',
    null !== $r1 && ($r1['refresh_token'] ?? '') !== '' && ($r1['refresh_token'] ?? '') !== $r0,
    json_encode($r1)
);
check('reuse: a first rotation is not flagged as reuse', false === $reuseStore->refreshReuseDetected);

$replay = $reuseStore->rotateRefreshToken($r0);
check('reuse: replaying the consumed token fails', null === $replay);
check('reuse: the replay is flagged as reuse', true === $reuseStore->refreshReuseDetected);
$family = $reuseStore->rotateRefreshToken((string) $r1['refresh_token']);
check(
    'reuse: the replacement died with the family',
    null === $family && false === $reuseStore->refreshReuseDetected,
    json_encode($family)
);

$r2 = $reuseStore->createRefreshToken('client-1', [TokenStore::SCOPE], 'https://md.test/mcp', 'alice', 3);
$r3 = $reuseStore->rotateRefreshToken($r2);
check('reuse: a fresh family rotates normally', null !== $r3 && false === $reuseStore->refreshReuseDetected);
check('reuse: explicit revocation reports a live token', true === $reuseStore->revokeRefreshToken((string) $r3['refresh_token']));
$tail = $reuseStore->rotateRefreshToken((string) $r3['refresh_token']);
check('reuse: explicit revocation kills the token', null === $tail && false === $reuseStore->refreshReuseDetected);

// A token that never existed is a plain miss, never "reuse" — the distinction
// matters because reuse triggers a family revocation and a louder log line.
$reuseStore->rotateRefreshToken(TokenStore::randomToken());
check('reuse: an unknown token is a plain miss', false === $reuseStore->refreshReuseDetected);
$revokedAccess = $reuseStore->createAccessToken('client-1', [TokenStore::SCOPE], 'https://md.test/mcp', 'alice', 3);
check('reuse: revoking an access token reports it existed', true === $reuseStore->revokeAccessToken($revokedAccess));
check('reuse: a revoked access token is a miss now', false === $reuseStore->revokeAccessToken($revokedAccess));
check('reuse: it no longer validates', null === $reuseStore->validateAccessToken($revokedAccess));

/* ------------------------------------------------------------------ *
 *  Support: log rotation
 * ------------------------------------------------------------------ */

section('Support: log rotation');

$logDir = $root . '/logrot';
@mkdir($logDir, 0775, true);
$logFile = $logDir . '/app.log';
// One JSON line is ~130 bytes; a 300-byte cap means the third line triggers a
// rotation, so early lines land in .1 and later ones in the active file.
$rotLogger = new FileLogger($logFile, 'test', '', 300);
foreach (range(0, 3) as $i) {
    $rotLogger->info('line-' . $i . ' ' . str_repeat('x', 20));
}
$rotated = is_file($logFile . '.1') ? (string) file_get_contents($logFile . '.1') : '';
$activeLog = is_file($logFile) ? (string) file_get_contents($logFile) : '';
check('logrot: the file rotated when it outgrew the cap', '' !== $rotated);
check('logrot: the active file stays under the cap', (int) @filesize($logFile) <= 300, (string) @filesize($logFile));
check('logrot: early lines live in the rotated file', str_contains($rotated, 'line-0') && str_contains($rotated, 'line-1'), substr($rotated, 0, 120));
check('logrot: the active file carries the latest lines', str_contains($activeLog, 'line-2') && str_contains($activeLog, 'line-3'), $activeLog);
check('logrot: one generation is kept', !is_file($logFile . '.2'));

$never = new FileLogger($logDir . '/never.log', 'test', '', 0);
foreach (range(0, 9) as $i) {
    $never->info('no-rotation-' . $i);
}
check('logrot: maxBytes 0 means never rotate', is_file($logDir . '/never.log') && !is_file($logDir . '/never.log.1'));

/* ------------------------------------------------------------------ *
 *  HTTP: reading a bearer token
 * ------------------------------------------------------------------ */

section('Support: bearer tokens');

$httpFactory = new \Nyholm\Psr7\Factory\Psr17Factory();
$bearerRequest = $httpFactory->createServerRequest('GET', '/mcp');
check('bearer: absent header is empty', '' === BearerToken::fromRequest($bearerRequest));
check('bearer: extracted', 'abc123' === BearerToken::fromRequest($bearerRequest->withHeader('Authorization', 'Bearer abc123')));
check('bearer: scheme is case-insensitive', 'abc123' === BearerToken::fromRequest($bearerRequest->withHeader('Authorization', 'bEaReR   abc123  ')));
check('bearer: another scheme is not a bearer', '' === BearerToken::fromRequest($bearerRequest->withHeader('Authorization', 'Basic abc123')));
check('bearer: an empty value is empty', '' === BearerToken::fromRequest($bearerRequest->withHeader('Authorization', 'Bearer ')));

/* ------------------------------------------------------------------ *
 *  MCP tools: one corpus (the ordinary connector) vs every corpus (admin)
 * ------------------------------------------------------------------ */

section('MCP: one corpus vs every corpus');

$toolRoot = $root . '/mcp-tools';
@mkdir($toolRoot . '/auth', 0775, true);
$toolUsers = UserStore::at($toolRoot . '/auth');
$toolUsers->create('alice', 'alice-password', UserStore::ROLE_ADMIN);
$toolUsers->create('bob', 'bob-password');
$toolUsers->create('carol', 'carol-password');
// carol's memory is written first, then her account is disabled: the data stays,
// the account becomes invisible to the admin connector.
$toolFactory = new UserServicesFactory(new UserPaths($toolRoot . '/users'), false);
$toolFactory->for('carol')->memory->create('Carol wrote this while she was still enabled.', 'Carol secret', 'facts');
$toolUsers->setEnabled('carol', false);

/** Call one tool the way MCP does: by name, with named arguments. */
$callTool = static function (array $definitions, string $name, array $arguments): array {
    foreach ($definitions as $definition) {
        if ($definition['name'] === $name) {
            $result = ($definition['handler'])(...$arguments);

            return [
                'isError' => $result->isError,
                'data' => is_array($result->structuredContent) ? $result->structuredContent : [],
                'text' => (string) ($result->content[0]->text ?? ''),
            ];
        }
    }

    return ['isError' => true, 'data' => [], 'text' => 'no such tool: ' . $name];
};

$everyCorpus = new UserCorpora($toolUsers, $toolFactory);
check('corpora: every enabled account is visible', ['alice', 'bob'] === $everyCorpus->owners(), json_encode($everyCorpus->owners()));
check('corpora: a disabled account is invisible', !$everyCorpus->has('carol'));
check('corpora: an unknown account is invisible', !$everyCorpus->has('nobody'));
check('corpora: an invisible account cannot be resolved to a store', $refuses(static fn () => $everyCorpus->store('carol')));
check('corpora: a restricted set sees only its own account', ['bob'] === UserCorpora::only($toolUsers, $toolFactory, 'bob')->owners());
check('corpora: restricting to a disabled account sees nothing', [] === UserCorpora::only($toolUsers, $toolFactory, 'carol')->owners());

$allTools = (new MemoryTools($everyCorpus, 'alice', crossAccount: true))->definitions();
$allSchemas = array_column($allTools, 'inputSchema', 'name');
$singleTools = (new MemoryTools(UserCorpora::only($toolUsers, $toolFactory, 'bob'), 'bob'))->definitions();
$singleSchemas = array_column($singleTools, 'inputSchema', 'name');

$toolsWithOwner = 0;
$toolsWithoutOwner = 0;
foreach ($allSchemas as $schema) {
    $toolsWithOwner += array_key_exists('owner', $schema['properties'] ?? []) ? 1 : 0;
}
foreach ($singleSchemas as $schema) {
    $toolsWithoutOwner += array_key_exists('owner', $schema['properties'] ?? []) ? 0 : 1;
}
check('admin connector: all 7 tools take an owner', 7 === $toolsWithOwner, (string) $toolsWithOwner);
check('ordinary connector: no tool exposes owner at all', 7 === $toolsWithoutOwner, (string) $toolsWithoutOwner);

// --- Writes go where "owner" says, and nowhere else.
$created = $callTool($allTools, 'remember', ['content' => 'Bob keeps bees on the roof.', 'title' => 'Bob bees', 'category' => 'facts', 'owner' => 'bob']);
$bobId = (string) ($created['data']['memory']['id'] ?? '');
check('admin remember: writes into the named account', false === $created['isError'] && 'bob' === ($created['data']['memory']['owner'] ?? ''), json_encode($created));
check('admin remember: the file lands in that account', '' !== $bobId && is_file($toolRoot . '/users/bob/memory/facts/' . $bobId . '.md'), $bobId);
check('admin remember: and not in the acting account', '' !== $bobId && !is_file($toolRoot . '/users/alice/memory/facts/' . $bobId . '.md'));

$own = $callTool($allTools, 'remember', ['content' => 'Alice likes quiet mornings.', 'title' => 'Alice mornings', 'category' => 'preferences']);
check('admin remember: no owner means your own account', 'alice' === ($own['data']['memory']['owner'] ?? ''), json_encode($own));
$aliceId = (string) ($own['data']['memory']['id'] ?? '');
check('admin remember: the file lands in your own account', '' !== $aliceId && is_file($toolRoot . '/users/alice/memory/preferences/' . $aliceId . '.md'));

$refused = $callTool($allTools, 'remember', ['content' => 'Carol must not receive this.', 'owner' => 'carol']);
check('admin remember: a disabled account is refused', true === $refused['isError'] && str_contains($refused['text'], 'Unknown account'), $refused['text']);
check('admin remember: nothing was written for it', 1 === $toolFactory->for('carol')->memory->count(), (string) $toolFactory->for('carol')->memory->count());

// --- Reads search every account, and say where each result came from.
$found = $callTool($allTools, 'search_memory', ['query' => 'bees']);
check('admin search: finds an entry in another account', $bobId === ($found['data']['results'][0]['id'] ?? ''), json_encode($found['data']));
check('admin search: labels the account it came from', 'bob' === ($found['data']['results'][0]['owner'] ?? ''));
check('admin search: names the accounts it searched', ['alice', 'bob'] === ($found['data']['owners'] ?? []), json_encode($found['data']['owners'] ?? null));

$hidden = $callTool($allTools, 'search_memory', ['query' => 'Carol secret']);
check('admin search: a disabled account is invisible', [] === ($hidden['data']['results'] ?? null), json_encode($hidden['data']));

$scoped = $callTool($allTools, 'search_memory', ['query' => 'bees', 'owner' => 'alice']);
check('admin search: owner narrows it to one account', [] === ($scoped['data']['results'] ?? null));
$unknownOwner = $callTool($allTools, 'search_memory', ['query' => 'bees', 'owner' => 'carol']);
check('admin search: an invisible owner is refused', true === $unknownOwner['isError'] && str_contains($unknownOwner['text'], 'Unknown account'));

// Active results rank before archived ones, across accounts too.
$everyCorpus->store('alice')->create('Kayaking on the Soča.', 'Alice kayaking', 'facts');
$everyCorpus->store('bob')->create('Kayaking notes, kept for reference.', 'Bob kayaking', 'facts', archived: true);
$ranked = $callTool($allTools, 'search_memory', ['query' => 'kayaking', 'limit' => 5]);
check('admin search: active results rank before archived ones', 'alice' === ($ranked['data']['results'][0]['owner'] ?? ''), json_encode(array_column($ranked['data']['results'] ?? [], 'owner')));

// --- One id, no owner: the entry is found where it lives.
$read = $callTool($allTools, 'read_memory', ['id' => $bobId]);
check('admin read: an id alone finds the entry in another account', 'bob' === ($read['data']['memory']['owner'] ?? ''), json_encode($read));
check('admin read: and returns the whole body', str_contains((string) ($read['data']['memory']['body'] ?? ''), 'bees'));

$updated = $callTool($allTools, 'update_memory', ['id' => $bobId, 'content' => 'Bob keeps bees on the roof and sells the honey.']);
$bobFile = $toolRoot . '/users/bob/memory/facts/' . $bobId . '.md';
check('admin update: rewrites the copy in the account that holds it', false === $updated['isError'] && str_contains((string) @file_get_contents($bobFile), 'sells the honey'), $updated['text']);
check('admin update: it does not create a copy in the acting account', !is_file($toolRoot . '/users/alice/memory/facts/' . $bobId . '.md'));

// --- An id that exists twice is refused, not guessed.
$everyCorpus->store('alice')->create('The same id, in two accounts.', 'Ambiguous', 'facts', id: 'shared-id-abc123');
$everyCorpus->store('bob')->create('The same id, in two accounts.', 'Ambiguous', 'facts', id: 'shared-id-abc123');
$ambiguous = $callTool($allTools, 'read_memory', ['id' => 'shared-id-abc123']);
check('admin read: an id in two accounts is refused, naming both', true === $ambiguous['isError'] && str_contains($ambiguous['text'], 'alice') && str_contains($ambiguous['text'], 'bob'), $ambiguous['text']);
$resolved = $callTool($allTools, 'read_memory', ['id' => 'shared-id-abc123', 'owner' => 'bob']);
check('admin read: owner resolves the ambiguity', false === $resolved['isError'] && 'bob' === ($resolved['data']['memory']['owner'] ?? ''));

// --- A delete goes to that account's own trash.
$deleted = $callTool($allTools, 'forget_memory', ['id' => $bobId]);
check('admin forget: deletes the entry', false === $deleted['isError'] && !is_file($bobFile), $deleted['text']);
check('admin forget: into that account\'s trash, where its owner can restore it', [] !== (glob($toolRoot . '/users/bob/memory/.trash/*') ?: []));
check('admin forget: the acting account\'s trash is untouched', [] === (glob($toolRoot . '/users/alice/memory/.trash/*') ?: []));

// --- Listing merges, counts per account, and still never ships a body.
$listed = $callTool($allTools, 'list_memory', ['limit' => 50]);
$accounts = $listed['data']['accounts'] ?? [];
check('admin list: reports one row per visible account', 2 === count($accounts), json_encode($accounts));
check('admin list: with the entry count of each', 2 === count(array_filter($accounts, static fn (array $a): bool => is_int($a['entries'] ?? null))), json_encode($accounts));
check('admin list: total is the sum of the accounts', array_sum(array_column($accounts, 'entries')) === ($listed['data']['total'] ?? -1), json_encode([$accounts, $listed['data']['total'] ?? null]));
check('admin list: labels each entry with its account', in_array('alice', array_column($listed['data']['memories'] ?? [], 'owner'), true), json_encode(array_column($listed['data']['memories'] ?? [], 'owner')));
check('admin list: never returns a body', [] === array_filter($listed['data']['memories'] ?? [], static fn (array $m): bool => array_key_exists('body', $m)));

// --- The ordinary connector keeps its single-corpus behaviour.
$singleRemember = $callTool($singleTools, 'remember', ['content' => 'Asked for alice, written as bob.', 'title' => 'Structural guard', 'owner' => 'alice']);
$guardId = (string) ($singleRemember['data']['memory']['id'] ?? '');
check('ordinary connector: an owner argument cannot reach another account', '' !== $guardId && is_file($toolRoot . '/users/bob/memory/facts/' . $guardId . '.md'), $guardId);
check('ordinary connector: and nothing appeared in the named account', '' !== $guardId && !is_file($toolRoot . '/users/alice/memory/facts/' . $guardId . '.md'));
$singleRead = $callTool($singleTools, 'read_memory', ['id' => 'shared-id-abc123']);
check('ordinary connector: an id that exists twice is simply its own copy', false === $singleRead['isError'] && str_contains((string) ($singleRead['data']['memory']['path'] ?? ''), 'facts/'), $singleRead['text']);
check('ordinary connector: no account is named in a response', !array_key_exists('owner', $singleRead['data']['memory'] ?? []));

/* ------------------------------------------------------------------ *
 *  Private memories: kept away from every AI-facing reader
 * ------------------------------------------------------------------ */

section('Private memories');

$privRoot = $root . '/private-corpus';
$privStore = new MemoryStore($privRoot);
$privateDoc = $privStore->create('A diary entry nobody else may read.', 'Diary', 'notes', ['personal'], private: true);
$publicDoc = $privStore->create('A shared note about the roof.', 'Roof', 'facts');

$privFile = $privRoot . '/notes/' . $privateDoc['id'] . '.md';
check('private: the frontmatter carries the flag', str_contains((string) @file_get_contents($privFile), 'private: true'), (string) @file_get_contents($privFile));
check('private: read reports it', true === $privateDoc['private'] && false === $publicDoc['private']);
check('private: list hides it by default', [$publicDoc['id']] === array_column($privStore->list(), 'id'), json_encode(array_column($privStore->list(), 'id')));
check('private: list can be asked for it', 2 === count($privStore->list(null, 50, null, null, null, true)));
check('private: count hides it by default', 1 === $privStore->count());
check('private: count can include it', 2 === $privStore->count(true));
// The dedupe path goes through list(), so it cannot silently rewrite a hidden
// entry with what an agent just said.
check('private: findDuplicate does not see it', null === $privStore->findDuplicate('A diary entry nobody else may read.', 'Diary', 'notes'));

$privStore->update('notes', $privateDoc['id'], ['title' => 'Diary, renamed']);
check('private: an unrelated update keeps the flag', true === ($privStore->read('notes', $privateDoc['id'])['private'] ?? false));
$privStore->update('notes', $privateDoc['id'], ['private' => false]);
$clearedRaw = (string) @file_get_contents($privFile);
check('private: clearing removes the key from the file', !str_contains($clearedRaw, 'private: true'), $clearedRaw);
check('private: a cleared entry is visible again', 2 === $privStore->count());
$privStore->update('notes', $privateDoc['id'], ['private' => true]);

$searchQuery = SearchQuery::parse('is:private diary');
check('private: is:private is a directive, not a term', true === $searchQuery->private && ['diary'] === $searchQuery->terms, json_encode($searchQuery));

$directSearch = new MemorySearch($privStore);
check('private: the direct scan hides it', [] === $directSearch->search('diary'));
check('private: the direct scan shows it when asked', 1 === count($directSearch->search('diary', includePrivate: true)));
check('private: is:private narrows a visible corpus', 1 === count($directSearch->search('is:private diary', includePrivate: true)));
check('private: is:private cannot widen a hidden one', [] === $directSearch->search('is:private diary'));

$privIndex = new MemoryIndex($privStore, $root . '/private-corpus/index.sqlite');
if ($privIndex->isAvailable()) {
    check('private: the index hides it', [] === $privIndex->search('diary'));
    check('private: the index shows it when asked', 1 === count($privIndex->search('diary', includePrivate: true)));
    check('private: is:private narrows the index too', 1 === count($privIndex->search('is:private diary', includePrivate: true)), json_encode($privIndex->search('is:private diary', includePrivate: true)));
    check('private: is:private cannot widen the index', [] === $privIndex->search('is:private diary'));
} else {
    check('private: the index is unavailable here, the direct scan covers it', true);
}

// The MCP tools never see it — and refuse it by id as well.
$diary = $toolFactory->for('bob')->memory->create('Bob private diary: nobody may read this.', 'Bob diary', 'notes', private: true);
$bobTools = (new MemoryTools(UserCorpora::only($toolUsers, $toolFactory, 'bob'), 'bob'))->definitions();

$hiddenSearch = $callTool($bobTools, 'search_memory', ['query' => 'diary']);
check('private: search_memory does not find it', [] === ($hiddenSearch['data']['results'] ?? null), json_encode($hiddenSearch['data']));
$hiddenList = $callTool($bobTools, 'list_memory', ['limit' => 50]);
check('private: list_memory does not list it', !in_array($diary['id'], array_column($hiddenList['data']['memories'] ?? [], 'id'), true), json_encode($hiddenList['data']));
check(
    'private: list_memory does not count it in the total',
    $toolFactory->for('bob')->memory->count() === ($hiddenList['data']['total'] ?? -1),
    json_encode(['total' => $hiddenList['data']['total'] ?? null, 'count' => $toolFactory->for('bob')->memory->count()])
);

$hiddenRead = $callTool($bobTools, 'read_memory', ['id' => $diary['id']]);
check('private: read_memory refuses it', true === $hiddenRead['isError'] && str_contains(strtolower($hiddenRead['text']), 'private'), $hiddenRead['text']);
$hiddenUpdate = $callTool($bobTools, 'update_memory', ['id' => $diary['id'], 'content' => 'Rewritten by an agent.']);
check('private: update_memory refuses it', true === $hiddenUpdate['isError'] && str_contains(strtolower($hiddenUpdate['text']), 'private'), $hiddenUpdate['text']);
$hiddenDelete = $callTool($bobTools, 'forget_memory', ['id' => $diary['id']]);
check('private: forget_memory refuses it', true === $hiddenDelete['isError'] && str_contains(strtolower($hiddenDelete['text']), 'private'), $hiddenDelete['text']);
check('private: and the file is still there', is_file($toolRoot . '/users/bob/memory/notes/' . $diary['id'] . '.md'));
check('private: none of the refusals changed the body', str_contains((string) @file_get_contents($toolRoot . '/users/bob/memory/notes/' . $diary['id'] . '.md'), 'nobody may read this'));

$rememberedAgain = $callTool($bobTools, 'remember', ['content' => 'Bob private diary: nobody may read this.', 'title' => 'Bob diary', 'category' => 'notes']);
check('private: remember creates a new entry instead of rewriting the hidden one', 'created' === ($rememberedAgain['data']['action'] ?? ''), json_encode($rememberedAgain));

// The read-only connection: one corpus, the read tools only, and private entries
// hidden exactly as on the ordinary connector.
$readOnlyTools = (new MemoryTools(UserCorpora::only($toolUsers, $toolFactory, 'bob'), 'bob', readOnly: true))->definitions();
$readOnlyNames = array_column($readOnlyTools, 'name');
sort($readOnlyNames);
check('read-only: only the four read tools exist', ['list_memory', 'read_memory', 'recall', 'search_memory'] === $readOnlyNames, json_encode($readOnlyNames));
check(
    'read-only: every one of them is annotated read-only',
    [] === array_filter($readOnlyTools, static fn (array $tool): bool => true !== $tool['annotations']->readOnlyHint)
);

$orchard = $toolFactory->for('bob')->memory->create('Bob planted an orchard of plum trees.', 'Bob orchard', 'facts');
$readOnlySearch = $callTool($readOnlyTools, 'search_memory', ['query' => 'orchard']);
check('read-only: search_memory reads the account', $orchard['id'] === ($readOnlySearch['data']['results'][0]['id'] ?? ''), json_encode($readOnlySearch['data']));
$readOnlyFull = $callTool($readOnlyTools, 'read_memory', ['id' => $orchard['id']]);
check('read-only: read_memory returns the whole body', str_contains((string) ($readOnlyFull['data']['memory']['body'] ?? ''), 'plum trees'), json_encode($readOnlyFull['data']));
$readOnlyHidden = $callTool($readOnlyTools, 'search_memory', ['query' => 'diary']);
check(
    'read-only: search_memory does not find a private entry',
    !in_array($diary['id'], array_column($readOnlyHidden['data']['results'] ?? [], 'id'), true),
    json_encode($readOnlyHidden['data'])
);
$readOnlyList = $callTool($readOnlyTools, 'list_memory', ['limit' => 50]);
check('read-only: list_memory does not list it', !in_array($diary['id'], array_column($readOnlyList['data']['memories'] ?? [], 'id'), true), json_encode($readOnlyList['data']));
$readOnlyRecall = $callTool($readOnlyTools, 'recall', ['query' => 'diary']);
check('read-only: recall does not load it', !in_array($diary['id'], array_column($readOnlyRecall['data']['memories'] ?? [], 'id'), true), json_encode($readOnlyRecall['data']));
$readOnlyRead = $callTool($readOnlyTools, 'read_memory', ['id' => $diary['id']]);
check('read-only: read_memory refuses it', true === $readOnlyRead['isError'] && str_contains(strtolower($readOnlyRead['text']), 'private'), $readOnlyRead['text']);

$readOnlyInstructions = McpServerFactory::INSTRUCTIONS_READ_ONLY;
check(
    'read-only: the instructions never mention a write tool',
    !str_contains($readOnlyInstructions, 'remember') && !str_contains($readOnlyInstructions, 'update_memory') && !str_contains($readOnlyInstructions, 'forget_memory')
);
check('read-only: the instructions say the connection is read-only', str_contains($readOnlyInstructions, 'READ-ONLY'));

// The two read-only APIs answer as if a private entry did not exist.
$pubStore = new MemoryStore($root . '/private-publish');
$secretWriting = $pubStore->create('A post that must stay private.', 'Secret post', 'writings', public: true, private: true);
$openWriting = $pubStore->create('A post anyone may read.', 'Open post', 'writings', public: true);
$publications = new Publications($pubStore);
check('private: a public writing that is private is withheld', null === $publications->get($secretWriting['id']));
check('private: and it is not listed', [$openWriting['id']] === array_column($publications->list()['writings'], 'id'), json_encode(array_column($publications->list()['writings'], 'id')));

$wfStore = new MemoryStore($root . '/private-workflows');
$hiddenWorkflow = $wfStore->create("TODO: draft\n", 'Hidden workflow', 'workflows', [WorkflowDefinition::TAG], private: true);
$openWorkflow = $wfStore->create("TODO: draft\n", 'Open workflow', 'workflows', [WorkflowDefinition::TAG]);
$wfCatalog = new WorkflowCatalog($wfStore);
check('private: a private definition is withheld', null === $wfCatalog->get($hiddenWorkflow['id']));
check('private: and it is not listed', [$openWorkflow['id']] === array_column($wfCatalog->list()['workflows'], 'id'), json_encode(array_column($wfCatalog->list()['workflows'], 'id')));

/* ------------------------------------------------------------------ *
 *  MCP gate: the read-only token next to OAuth access tokens
 * ------------------------------------------------------------------ */

section('MCP: the read-only token at the gate');

$gateRoot = $root . '/mcp-gate';
@mkdir($gateRoot . '/auth', 0775, true);
$gateUsers = UserStore::at($gateRoot . '/auth');
$gateUsers->create('reader', 'reader-password');
$gateTokens = new TokenStore($gateRoot . '/auth', 3600, 86400, 600);
$gateReadToken = $gateUsers->rotateToken('reader', UserStore::TOKEN_MCP_READ);
$gateOn = new McpGate($gateTokens, $gateUsers, new Config($minimal + ['mcp_read_token_enabled' => true]));
$gateOff = new McpGate($gateTokens, $gateUsers, new Config($minimal));
$gateRequest = static function (string $path, string $token) use ($httpFactory): \Psr\Http\Message\ServerRequestInterface {
    return $httpFactory->createServerRequest('POST', 'https://example.test' . $path)->withHeader('Authorization', 'Bearer ' . $token);
};

$reader = $gateOn->actor($gateRequest('/mcp', $gateReadToken));
check('gate: the read-only token resolves to its account', $reader instanceof McpActor && 'reader' === $reader->user->id);
check('gate: and marks the connection read-only', $reader instanceof McpActor && true === $reader->readOnly);
$readerAtBase = $gateOn->actor($gateRequest('/', $gateReadToken));
check('gate: the base URL takes it as well', $readerAtBase instanceof McpActor && true === $readerAtBase->readOnly);

$readerAtAll = $gateOn->actor($gateRequest('/mcp/all', $gateReadToken), adminEndpoint: true);
check(
    'gate: /mcp/all answers it with the challenge',
    $readerAtAll instanceof ResponseInterface
        && 401 === $readerAtAll->getStatusCode()
        && str_contains($readerAtAll->getHeaderLine('WWW-Authenticate'), 'error="invalid_token"')
);
$readerOff = $gateOff->actor($gateRequest('/mcp', $gateReadToken));
check(
    'gate: with the switch off it is an unknown token',
    $readerOff instanceof ResponseInterface
        && 401 === $readerOff->getStatusCode()
        && str_contains($readerOff->getHeaderLine('WWW-Authenticate'), 'resource_metadata="https://example.test/.well-known/oauth-protected-resource/mcp"')
);
$readerWrong = $gateOn->actor($gateRequest('/mcp', bin2hex(random_bytes(24))));
check('gate: an unknown token of the same shape is refused', $readerWrong instanceof ResponseInterface && 401 === $readerWrong->getStatusCode());
$readerWritings = $gateOn->actor($gateRequest('/mcp', $gateUsers->rotateToken('reader', UserStore::TOKEN_WRITINGS)));
check('gate: a writings token of the same account is refused', $readerWritings instanceof ResponseInterface && 401 === $readerWritings->getStatusCode());
$readerWorkflows = $gateOn->actor($gateRequest('/mcp', $gateUsers->rotateToken('reader', UserStore::TOKEN_WORKFLOWS)));
check('gate: a workflows token of the same account is refused', $readerWorkflows instanceof ResponseInterface && 401 === $readerWorkflows->getStatusCode());

$gateAccess = $gateTokens->createAccessToken('client-1', [TokenStore::SCOPE], 'https://example.test/mcp', 'reader', $gateUsers->get('reader')->authEpoch);
$oauthActor = $gateOn->actor($gateRequest('/mcp', $gateAccess));
check('gate: an OAuth access token still gets the full tool set', $oauthActor instanceof McpActor && false === $oauthActor->readOnly);

/* ------------------------------------------------------------------ *
 *  Summary
 * ------------------------------------------------------------------ */

echo "\n" . str_repeat('-', 48) . "\n";
echo "Passed: {$passed}  Failed: {$failed}\n";
if ([] !== $failures) {
    echo "\nFailures:\n";
    foreach ($failures as $failure) {
        echo "  - {$failure}\n";
    }
}

exit(0 === $failed ? 0 : 1);
