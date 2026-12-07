<?php
/**
 * get_state: the single request the page makes on load. It must return what
 * the four individual read actions return, each part in exactly the same
 * shape, so the frontend can parse it the same way.
 *
 * Run from the repository root:
 *   vendor/bin/phpunit -c plugins/ImaticBugnotesTags/phpunit.xml --testsuite integration
 */

require_once dirname(__DIR__) . '/ImaticBugnotesTagsIntegrationCase.php';

class StateTest extends ImaticBugnotesTagsIntegrationCase
{
    public function test_get_state_is_registered_as_an_action(): void
    {
        $t_actions = plugin_get('ImaticBugnotesTags')->getActions();

        $this->assertArrayHasKey(ImaticBugnotesTagsPlugin::GET_STATE, $t_actions);
        $this->assertSame('get_state', ImaticBugnotesTagsPlugin::GET_STATE);
    }

    public function test_get_state_on_a_bug_without_data(): void
    {
        $t_bug_id = $this->createIssue();

        $t_state = $this->callAction(ImaticBugnotesTagsPlugin::GET_STATE, ['bugId' => $t_bug_id]);

        $this->assertSame(200, $this->lastStatus);
        $this->assertSame(
            [
                'highlights' => [],
                'collapsed'  => [],
                'fold_mode'  => ['enabled' => false],
                'reactions'  => [],
            ],
            $t_state
        );
    }

    public function test_get_state_matches_the_individual_actions(): void
    {
        $t_bug_id = $this->createIssue();
        $t_note_1 = $this->addNote($t_bug_id, 'first');
        $t_note_2 = $this->addNote($t_bug_id, 'second');

        $this->callAction(ImaticBugnotesTagsPlugin::HIGHLIGHT, [
            'bugId' => $t_bug_id, 'bugnoteId' => 'c' . $t_note_1,
        ]);
        $this->callAction(ImaticBugnotesTagsPlugin::COLLAPSE, [
            'bugId' => $t_bug_id, 'bugnoteId' => 'c' . $t_note_2,
        ]);
        $this->callAction(ImaticBugnotesTagsPlugin::SET_FOLD_MODE, [
            'bugId' => $t_bug_id, 'enabled' => true,
        ]);
        $this->callAction(ImaticBugnotesTagsPlugin::REACTION, [
            'bugId' => $t_bug_id, 'bugnoteId' => 'c' . $t_note_2, 'emoji' => '👍',
        ]);

        $t_state = $this->callAction(ImaticBugnotesTagsPlugin::GET_STATE, ['bugId' => $t_bug_id]);
        $this->assertSame(200, $this->lastStatus);

        $this->assertSame(['highlights', 'collapsed', 'fold_mode', 'reactions'], array_keys($t_state));

        $this->assertSame(
            $this->callAction(ImaticBugnotesTagsPlugin::GET_HIGHLIGHTS, ['bugId' => $t_bug_id]),
            $t_state['highlights']
        );
        $this->assertSame(
            $this->callAction(ImaticBugnotesTagsPlugin::GET_COLLAPSED, ['bugId' => $t_bug_id]),
            $t_state['collapsed']
        );
        $this->assertSame(
            $this->callAction(ImaticBugnotesTagsPlugin::GET_FOLD_MODE, ['bugId' => $t_bug_id]),
            $t_state['fold_mode']
        );
        $this->assertSame(
            $this->callAction(ImaticBugnotesTagsPlugin::GET_REACTIONS, ['bugId' => $t_bug_id]),
            $t_state['reactions']
        );

        # And the content is what was written above, not just "equal".
        $this->assertContains('c' . $t_note_1, $t_state['highlights']);
        $this->assertSame(['c' . $t_note_2], $t_state['collapsed']);
        $this->assertSame(['enabled' => true], $t_state['fold_mode']);
        $this->assertCount(1, $t_state['reactions']);
        $this->assertSame('👍', $t_state['reactions'][0]['emoji']);
        $this->assertSame((string)$t_note_2, (string)$t_state['reactions'][0]['bugnote_id']);
    }
}
