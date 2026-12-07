<?php
/**
 * Access control (IMPROVEMENTS.md #3): every action must check that the
 * current user can actually see the bug it targets, not just that they are
 * logged in somewhere.
 *
 * Read actions (get_*) run automatically on page load, so for a bug that does
 * not exist or is not visible they answer HTTP 200 with an empty result of
 * their usual shape instead of a 4xx (a fail2ban jail on production bans an
 * IP after a burst of 4xx responses). Write actions keep answering 403.
 *
 * The CSRF half of that rule (a stale token on a read gives an empty 200, on
 * a write a 403) cannot be exercised here: the token check always passes
 * under the CLI SAPI, see ImaticBugnotesTagsIntegrationCase.
 *
 * Run from the repository root:
 *   vendor/bin/phpunit -c plugins/ImaticBugnotesTags/phpunit.xml --testsuite integration
 */

require_once dirname(__DIR__) . '/ImaticBugnotesTagsIntegrationCase.php';

class AccessControlTest extends ImaticBugnotesTagsIntegrationCase
{
    const NONEXISTENT_BUG_ID = 999999999;

    /**
     * @return array<string, mixed> read action => its empty result
     */
    private function emptyReadResults(): array
    {
        return [
            ImaticBugnotesTagsPlugin::GET_HIGHLIGHTS => [],
            ImaticBugnotesTagsPlugin::GET_REACTIONS  => [],
            ImaticBugnotesTagsPlugin::GET_COLLAPSED  => [],
            ImaticBugnotesTagsPlugin::GET_FOLD_MODE  => ['enabled' => false],
            ImaticBugnotesTagsPlugin::GET_STATE      => [
                'highlights' => [],
                'collapsed'  => [],
                'fold_mode'  => ['enabled' => false],
                'reactions'  => [],
            ],
        ];
    }

    public function test_unknown_action_is_rejected(): void
    {
        $t_result = $this->callAction('not-a-real-action');

        $this->assertSame(['status' => 'error', 'message' => 'Invalid action'], $t_result);
        $this->assertSame(200, $this->lastStatus);
    }

    /**
     * pages/manageBugnoteHighlights.php passes json_decode() of the request
     * body straight in, which is null for an empty or invalid body. That used
     * to be a TypeError (HTTP 500).
     */
    public function test_malformed_body_is_an_invalid_action(): void
    {
        foreach ([null, 'get_state', 42, [], ['action' => ['get_state']], ['bugId' => 1]] as $t_body) {
            $t_result = $this->callRaw($t_body);

            $this->assertSame(
                ['status' => 'error', 'message' => 'Invalid action'],
                $t_result,
                'body: ' . var_export($t_body, true)
            );
            $this->assertSame(200, $this->lastStatus, 'body: ' . var_export($t_body, true));
        }
    }

    public function test_read_actions_on_nonexistent_bug_return_empty_result(): void
    {
        foreach ($this->emptyReadResults() as $t_action => $t_empty) {
            $t_result = $this->callAction($t_action, ['bugId' => self::NONEXISTENT_BUG_ID]);

            $this->assertSame($t_empty, $t_result, $t_action);
            $this->assertSame(200, $this->lastStatus, $t_action . ' must not answer with a 4xx');
        }
    }

    /**
     * The original fail2ban trigger: view_user_page.php?id=210 sent the user
     * id as bugId. Non-numeric garbage must not 4xx either.
     */
    public function test_read_actions_with_invalid_bug_id_return_empty_result(): void
    {
        foreach (['abc', 0, -5] as $t_bug_id) {
            $t_result = $this->callAction(ImaticBugnotesTagsPlugin::GET_STATE, ['bugId' => $t_bug_id]);

            $this->assertSame($this->emptyReadResults()[ImaticBugnotesTagsPlugin::GET_STATE], $t_result);
            $this->assertSame(200, $this->lastStatus);
        }
    }

    public function test_write_actions_on_nonexistent_bug_are_denied(): void
    {
        $t_bug_id = $this->createIssue();
        $t_note_id = $this->addNote($t_bug_id);

        $t_writes = [
            ImaticBugnotesTagsPlugin::HIGHLIGHT      => ['bugnoteId' => 'c' . $t_note_id],
            ImaticBugnotesTagsPlugin::REACTION       => ['bugnoteId' => 'c' . $t_note_id, 'emoji' => '👍'],
            ImaticBugnotesTagsPlugin::COLLAPSE       => ['bugnoteId' => 'c' . $t_note_id],
            ImaticBugnotesTagsPlugin::COLLAPSE_ALL   => [],
            ImaticBugnotesTagsPlugin::SET_FOLD_MODE  => ['enabled' => true],
        ];

        foreach ($t_writes as $t_action => $t_data) {
            $t_result = $this->callAction($t_action, ['bugId' => self::NONEXISTENT_BUG_ID] + $t_data);

            $this->assertSame(['status' => 'error', 'message' => 'Access denied'], $t_result, $t_action);
            $this->assertSame(403, $this->lastStatus, $t_action);
        }
    }

    public function test_write_action_without_bug_id_is_denied(): void
    {
        $t_bug_id = $this->createIssue();
        $t_note_id = $this->addNote($t_bug_id);

        $t_result = $this->callAction(ImaticBugnotesTagsPlugin::HIGHLIGHT, ['bugnoteId' => 'c' . $t_note_id]);

        $this->assertSame(['status' => 'error', 'message' => 'Access denied'], $t_result);
        $this->assertSame(403, $this->lastStatus);
        $this->assertNotContains('c' . $t_note_id, $this->callAction(ImaticBugnotesTagsPlugin::GET_HIGHLIGHTS));
    }

    /**
     * A bugnote id that does not exist, or that belongs to a different bug
     * than the one the request names (and was access-checked against), is
     * refused.
     */
    public function test_write_action_on_foreign_or_missing_bugnote_is_denied(): void
    {
        $t_bug_a = $this->createIssue();
        $t_bug_b = $this->createIssue();
        $t_note_b = $this->addNote($t_bug_b);

        foreach (['c' . $t_note_b, 'c999999999', ''] as $t_bugnote_id) {
            $t_result = $this->callAction(ImaticBugnotesTagsPlugin::COLLAPSE, [
                'bugId'     => $t_bug_a,
                'bugnoteId' => $t_bugnote_id,
            ]);

            $this->assertSame(['status' => 'error', 'message' => 'Access denied'], $t_result, $t_bugnote_id);
            $this->assertSame(403, $this->lastStatus, $t_bugnote_id);
        }

        $this->assertSame([], $this->callAction(ImaticBugnotesTagsPlugin::GET_COLLAPSED, ['bugId' => $t_bug_a]));
        $this->assertSame([], $this->callAction(ImaticBugnotesTagsPlugin::GET_COLLAPSED, ['bugId' => $t_bug_b]));
    }

    /**
     * A user with no membership on a private project, and a global access
     * level below $g_private_project_threshold, must not be able to act on an
     * issue inside it - even if they know its id. Reads give them the empty
     * result (no data leaks, no 4xx), writes are refused with 403.
     */
    public function test_user_without_project_access_is_denied(): void
    {
        $t_project_id = project_create(
            'BNT access test ' . uniqid(),
            'Created by the ImaticBugnotesTags test suite',
            VS_PUBLIC,
            VS_PRIVATE
        );

        $t_bug = new BugData;
        $t_bug->project_id = $t_project_id;
        $t_bug->reporter_id = auth_get_current_user_id();
        $t_bug->summary = 'BNT access test issue';
        $t_bug->description = 'Created by the ImaticBugnotesTags test suite';
        $t_bug_id = $t_bug->create();
        $t_note_id = $this->addNote($t_bug_id);

        # Data that would leak if the read check did not apply.
        $this->callAction(ImaticBugnotesTagsPlugin::REACTION, [
            'bugId' => $t_bug_id, 'bugnoteId' => 'c' . $t_note_id, 'emoji' => '👍',
        ]);
        $this->assertCount(1, $this->callAction(ImaticBugnotesTagsPlugin::GET_REACTIONS, ['bugId' => $t_bug_id]));

        $t_stranger = self::createUser(VIEWER);

        try {
            self::assertTrue(auth_attempt_script_login($t_stranger['username'], $t_stranger['password']));

            foreach ($this->emptyReadResults() as $t_action => $t_empty) {
                $t_result = $this->callAction($t_action, ['bugId' => $t_bug_id]);

                $this->assertSame($t_empty, $t_result, $t_action);
                $this->assertSame(200, $this->lastStatus, $t_action);
            }

            foreach ([ImaticBugnotesTagsPlugin::COLLAPSE, ImaticBugnotesTagsPlugin::REACTION] as $t_action) {
                $t_result = $this->callAction($t_action, [
                    'bugId' => $t_bug_id, 'bugnoteId' => 'c' . $t_note_id, 'emoji' => '🎉',
                ]);

                $this->assertSame(['status' => 'error', 'message' => 'Access denied'], $t_result, $t_action);
                $this->assertSame(403, $this->lastStatus, $t_action);
            }
        } finally {
            $this->loginAsAdmin();
            db_query(
                'DELETE FROM ' . db_get_table('imatic_bugnote_reactions') . ' WHERE bug_id = ' . db_param(),
                [$t_bug_id]
            );
            bug_delete($t_bug_id);
            project_delete($t_project_id);
            user_delete($t_stranger['id']);
        }
    }
}
