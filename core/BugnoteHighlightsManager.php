<?php
/**
 * Handles every JSON action posted from the bugnote UI: highlight/unhighlight,
 * emoji reactions, per-note collapse, fold-all and the "hide unsaved" group
 * fold mode.
 *
 * Split out of pages/manageBugnoteHighlights.php so it can be instantiated
 * directly from tests (see tests/ImaticBugnotesTagsIntegrationCase.php)
 * without going through the HTTP entry point.
 */
class BugnoteHighlightsManager
{
    private array $data;
    private $responseData;
    private $plugin;
    private $bugnote;
    private array $actions;
    private array $actionHandlers;

    /**
     * @param mixed $data decoded JSON request body; anything that is not an
     *                    array (e.g. json_decode() of an empty or invalid
     *                    body returns null) is treated as an empty request.
     */
    public function __construct($data)
    {
        $this->data    = is_array($data) ? $data : [];
        $this->plugin  = plugin_get('ImaticBugnotesTags');
        $this->actions = $this->plugin->getActions();
        $this->bugnote = [];

        $this->actionHandlers = [
            $this->plugin::HIGHLIGHT      => 'highlight',
            $this->plugin::UNHIGHLIGHT    => 'unhighlight',
            $this->plugin::GET_HIGHLIGHTS => 'getHighlights',
            $this->plugin::REACTION       => 'addReaction',
            $this->plugin::UNSAVE_REACTION => 'deleteReaction',
            $this->plugin::GET_REACTIONS  => 'getAllReactionsByBugId',
            $this->plugin::COLLAPSE       => 'collapse',
            $this->plugin::UNCOLLAPSE     => 'uncollapse',
            $this->plugin::GET_COLLAPSED  => 'getCollapsed',
            $this->plugin::SET_FOLD_MODE  => 'setFoldMode',
            $this->plugin::GET_FOLD_MODE  => 'getFoldMode',
            $this->plugin::COLLAPSE_ALL   => 'collapseAll',
            $this->plugin::UNCOLLAPSE_ALL => 'uncollapseAll',
            $this->plugin::GET_STATE      => 'getState',
        ];

        $this->handleAction();
    }

    /**
     * Read actions run automatically on page load. A stale CSRF token (e.g. a
     * page left open for a long time) or a bug that no longer exists / is not
     * visible to the user is a normal situation there, so they answer 200
     * with an empty result of their usual shape - never a 4xx, which a
     * fail2ban jail on production counts against the client IP. Nothing about
     * the bug leaks: the result is the same as for a bug without any data.
     *
     * Write actions keep answering 403 for the same situations.
     */
    private function handleAction(): void
    {
        $action = $this->data['action'] ?? null;

        if (!is_string($action) || !array_key_exists($action, $this->actions)) {
            $this->responseData = ['status' => 'error', 'message' => 'Invalid action'];
            return;
        }

        $isRead = in_array($action, $this->plugin->getReadActions(), true);

        if (!$this->isCsrfTokenValid()) {
            if ($isRead) {
                $this->responseData = $this->emptyReadResult($action);
                return;
            }
            http_response_code(403);
            $this->responseData = ['status' => 'error', 'message' => 'Invalid or missing CSRF token'];
            return;
        }

        if ($isRead) {
            if (!$this->currentUserCanAccessBug()) {
                $this->responseData = $this->emptyReadResult($action);
                return;
            }
        } elseif (!$this->currentUserCanWrite($action)) {
            http_response_code(403);
            $this->responseData = ['status' => 'error', 'message' => 'Access denied'];
            return;
        }

        $handlerMethod = $this->actionHandlers[$action];
        $this->$handlerMethod();
    }

    /**
     * The result a read action returns when it may not read anything: the
     * same shape as its normal result, without data.
     */
    private function emptyReadResult(string $action)
    {
        switch ($action) {
            case $this->plugin::GET_FOLD_MODE:
                return ['enabled' => false];
            case $this->plugin::GET_STATE:
                return [
                    'highlights' => [],
                    'collapsed'  => [],
                    'fold_mode'  => ['enabled' => false],
                    'reactions'  => [],
                ];
            default:
                // get_highlights, get_collapsed, get_reactions: a plain list
                return [];
        }
    }

    /**
     * Same check as form_security_validate(), but without its
     * trigger_error(ERROR_FORM_TOKEN_INVALID), which halts the request with
     * an HTML error page and HTTP 403 - the caller decides what an invalid
     * token means for its action instead.
     */
    private function isCsrfTokenValid(): bool
    {
        if (PHP_CLI == php_mode() || OFF == config_get_global('form_security_validation')) {
            return true;
        }

        $t_input = $this->data['csrfToken'] ?? '';
        if (!is_string($t_input) || $t_input === '') {
            return false;
        }

        $t_form_name = ImaticBugnotesTagsPlugin::CSRF_FORM_NAME;
        $t_tokens    = session_get('form_security_tokens', []);
        if (!isset($t_tokens[$t_form_name]) || !is_array($t_tokens[$t_form_name])) {
            return false;
        }

        // The first 8 characters of a token are the date it was issued on.
        $t_date = substr($t_input, 0, 8);
        return isset($t_tokens[$t_form_name][$t_date][$t_input]);
    }

    /**
     * Read access: without a bugId only the user's own, bug-independent data
     * can be read (get_highlights), so that is allowed.
     */
    private function currentUserCanAccessBug(): bool
    {
        if (!isset($this->data['bugId'])) {
            return true;
        }

        $bugId = (int)$this->data['bugId'];
        return $bugId > 0 && bug_exists($bugId) && access_has_bug_level(VIEWER, $bugId, $this->getUserId());
    }

    /**
     * Write access: the bug must be given and visible to the user, and the
     * bugnote an action works on must exist and belong to that bug. Loads
     * $this->bugnote for the handlers.
     */
    private function currentUserCanWrite(string $action): bool
    {
        if (!isset($this->data['bugId']) || !$this->currentUserCanAccessBug()) {
            return false;
        }

        $t_needs_bugnote = in_array($action, [
            $this->plugin::HIGHLIGHT,
            $this->plugin::UNHIGHLIGHT,
            $this->plugin::REACTION,
            $this->plugin::UNSAVE_REACTION,
            $this->plugin::COLLAPSE,
            $this->plugin::UNCOLLAPSE,
        ], true);

        if (!$t_needs_bugnote) {
            return true;
        }

        $this->bugnote = $this->getBugnote();
        return !empty($this->bugnote)
            && (int)$this->bugnote['bug_id'] === (int)$this->data['bugId'];
    }

    /**
     * @return array the bugnote addressed by bugnoteId ("c123" or "123"),
     *               or an empty array if it is missing or does not exist
     */
    private function getBugnote(): array
    {
        if (!isset($this->data['bugnoteId']) || !is_scalar($this->data['bugnoteId'])) {
            return [];
        }

        $bugnoteId = (int)ltrim((string)$this->data['bugnoteId'], 'c');
        if ($bugnoteId <= 0 || !bugnote_exists($bugnoteId)) {
            return [];
        }

        return (array)bugnote_get($bugnoteId);
    }

    private function getUserId(): int
    {
        return auth_get_current_user_id();
    }

    // --- Highlights ---

    private function highlight(): void
    {
        $userId    = $this->getUserId();
        $bugId     = $this->data['bugId'];
        $bugnoteId = $this->bugnote['id'];

        if ($this->highlightExists($bugnoteId, $userId)) {
            $this->responseData = ['status' => 'error', 'message' => 'Bugnote already highlighted'];
            return;
        }

        $query = 'INSERT INTO ' . db_get_table('imatic_bugnote_highlights')
               . ' (bug_id, bugnote_id, user_id, created_at) VALUES ('
               . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ')';
        db_query($query, [$bugId, $bugnoteId, $userId, time()]);

        $this->responseData = ['status' => 'success', 'message' => 'Bugnote highlighted'];
    }

    private function unhighlight(): void
    {
        $userId    = $this->getUserId();
        $bugnoteId = $this->bugnote['id'];

        $query = 'DELETE FROM ' . db_get_table('imatic_bugnote_highlights')
               . ' WHERE bugnote_id = ' . db_param()
               . ' AND user_id = '      . db_param();
        db_query($query, [$bugnoteId, $userId]);

        $this->responseData = ['status' => 'success', 'message' => 'Bugnote unhighlighted'];
    }

    private function getHighlights(): void
    {
        $this->responseData = $this->fetchHighlights();
    }

    /**
     * @return string[] ids ("c123") of every bugnote the user highlighted,
     *                  on any bug - the list is per user, not per bug
     */
    private function fetchHighlights(): array
    {
        $userId = $this->getUserId();

        $query       = 'SELECT bugnote_id FROM ' . db_get_table('imatic_bugnote_highlights')
                     . ' WHERE user_id = ' . db_param();
        $queryResult = db_query($query, [$userId]);

        $highlights = [];
        while ($row = db_fetch_array($queryResult)) {
            $highlights[] = 'c' . $row['bugnote_id'];
        }
        return $highlights;
    }

    private function highlightExists(int $bugnoteId, int $userId): bool
    {
        $query       = 'SELECT id FROM ' . db_get_table('imatic_bugnote_highlights')
                     . ' WHERE bugnote_id = ' . db_param()
                     . ' AND user_id = '      . db_param();
        $queryResult = db_query($query, [$bugnoteId, $userId]);
        return db_num_rows($queryResult) > 0;
    }

    // --- Reactions ---

    private function addReaction(): void
    {
        $userId    = $this->getUserId();
        $username  = user_get_username($userId);
        $bugId     = $this->data['bugId'];
        $bugnoteId = $this->bugnote['id'];

        if ($id = $this->reactionExists($bugnoteId, $userId, $this->data['emoji'])) {
            $this->deleteReactionById($id);
            $this->responseData = [
                'status'   => 'success',
                'message'  => 'Reaction unsaved',
                'action'   => 'delete',
                'username' => $username,
            ];
            return;
        }

        $query = 'INSERT INTO ' . db_get_table('imatic_bugnote_reactions')
               . ' (bug_id, bugnote_id, user_id, emoji, username, created_at) VALUES ('
               . db_param() . ', ' . db_param() . ', ' . db_param() . ', '
               . db_param() . ', ' . db_param() . ', ' . db_param() . ')';
        db_query($query, [$bugId, $bugnoteId, $userId, $this->data['emoji'], $username, time()]);

        $this->responseData = [
            'status'   => 'success',
            'message'  => 'Reaction saved',
            'action'   => 'save',
            'username' => $username,
        ];
    }

    private function reactionExists(int $bugnoteId, int $userId, string $emoji)
    {
        $query       = 'SELECT id FROM ' . db_get_table('imatic_bugnote_reactions')
                     . ' WHERE bugnote_id = ' . db_param()
                     . ' AND user_id = '      . db_param()
                     . ' AND emoji = '        . db_param();
        $queryResult = db_query($query, [$bugnoteId, $userId, $emoji]);

        if (db_num_rows($queryResult) === 0) {
            return false;
        }
        return db_fetch_array($queryResult)['id'];
    }

    private function deleteReaction(): void
    {
        $userId    = $this->getUserId();
        $bugnoteId = $this->bugnote['id'];
        $emoji     = $this->data['emoji'];

        $id = $this->reactionExists($bugnoteId, $userId, $emoji);
        if (!$id) {
            $this->responseData = ['status' => 'error', 'message' => 'Reaction not found'];
            return;
        }

        $this->deleteReactionById($id);
    }

    private function deleteReactionById(int $reactionId): void
    {
        $query = 'DELETE FROM ' . db_get_table('imatic_bugnote_reactions')
               . ' WHERE id = ' . db_param();
        db_query($query, [$reactionId]);

        $this->responseData = ['status' => 'success', 'message' => 'Reaction unsaved'];
    }

    public function getAllReactionsByBugId(): void
    {
        $this->responseData = $this->fetchReactions();
    }

    /**
     * @return array[] every reaction row on the bug, of every user
     */
    private function fetchReactions(): array
    {
        $bugId = $this->data['bugId'] ?? null;

        $query       = 'SELECT * FROM ' . db_get_table('imatic_bugnote_reactions')
                     . ' WHERE bug_id = ' . db_param();
        $queryResult = db_query($query, [$bugId]);

        $reactions = [];
        while ($row = db_fetch_array($queryResult)) {
            $reactions[] = $row;
        }
        return $reactions;
    }

    // --- Collapse ---

    private function collapse(): void
    {
        $userId    = $this->getUserId();
        $bugId     = $this->data['bugId'];
        $bugnoteId = $this->bugnote['id'];

        if ($this->collapseExists($bugnoteId, $userId)) {
            $this->responseData = ['status' => 'success', 'message' => 'Already collapsed'];
            return;
        }

        $query = 'INSERT INTO ' . db_get_table('imatic_bugnote_collapse')
               . ' (bug_id, bugnote_id, user_id, created_at) VALUES ('
               . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ')';
        db_query($query, [$bugId, $bugnoteId, $userId, time()]);

        $this->responseData = ['status' => 'success', 'message' => 'Bugnote collapsed'];
    }

    private function uncollapse(): void
    {
        $userId    = $this->getUserId();
        $bugnoteId = $this->bugnote['id'];

        $query = 'DELETE FROM ' . db_get_table('imatic_bugnote_collapse')
               . ' WHERE bugnote_id = ' . db_param()
               . ' AND user_id = '      . db_param();
        db_query($query, [$bugnoteId, $userId]);

        $this->responseData = ['status' => 'success', 'message' => 'Bugnote uncollapsed'];
    }

    private function collapseExists(int $bugnoteId, int $userId): bool
    {
        $query       = 'SELECT id FROM ' . db_get_table('imatic_bugnote_collapse')
                     . ' WHERE bugnote_id = ' . db_param()
                     . ' AND user_id = '      . db_param();
        $queryResult = db_query($query, [$bugnoteId, $userId]);
        return db_num_rows($queryResult) > 0;
    }

    private function getCollapsed(): void
    {
        $this->responseData = $this->fetchCollapsed();
    }

    /**
     * @return string[] ids ("c123") of the bug's notes the user collapsed
     */
    private function fetchCollapsed(): array
    {
        $userId = $this->getUserId();
        $bugId  = $this->data['bugId'] ?? null;

        $query       = 'SELECT bugnote_id FROM ' . db_get_table('imatic_bugnote_collapse')
                     . ' WHERE bug_id = '  . db_param()
                     . ' AND user_id = '   . db_param();
        $queryResult = db_query($query, [$bugId, $userId]);

        $collapsed = [];
        while ($row = db_fetch_array($queryResult)) {
            $collapsed[] = 'c' . $row['bugnote_id'];
        }
        return $collapsed;
    }

    /**
     * Collapse every bugnote that currently exists on the bug (snapshot).
     * Notes added later are NOT collapsed — that is the point of this action:
     * it simulates "mark everything up to now as read".
     */
    private function collapseAll(): void
    {
        $userId = $this->getUserId();
        $bugId  = (int)$this->data['bugId'];

        $t_collapse = db_get_table('imatic_bugnote_collapse');

        $query       = 'SELECT id FROM ' . db_get_table('bugnote')
                     . ' WHERE bug_id = ' . db_param();
        $queryResult = db_query($query, [$bugId]);

        $collapsed = [];
        while ($row = db_fetch_array($queryResult)) {
            $bugnoteId = (int)$row['id'];
            $collapsed[] = 'c' . $bugnoteId;

            if ($this->collapseExists($bugnoteId, $userId)) {
                continue;
            }

            db_query(
                'INSERT INTO ' . $t_collapse . ' (bug_id, bugnote_id, user_id, created_at) VALUES ('
                . db_param() . ', ' . db_param() . ', ' . db_param() . ', ' . db_param() . ')',
                [$bugId, $bugnoteId, $userId, time()]
            );
        }

        $this->responseData = ['status' => 'success', 'collapsed' => $collapsed];
    }

    private function uncollapseAll(): void
    {
        $userId = $this->getUserId();
        $bugId  = (int)$this->data['bugId'];

        $query = 'DELETE FROM ' . db_get_table('imatic_bugnote_collapse')
               . ' WHERE bug_id = ' . db_param()
               . ' AND user_id = '  . db_param();
        db_query($query, [$bugId, $userId]);

        $this->responseData = ['status' => 'success', 'collapsed' => []];
    }

    // --- Fold mode ---

    private function setFoldMode(): void
    {
        $userId  = $this->getUserId();
        $bugId   = $this->data['bugId'];
        $enabled = !empty($this->data['enabled']);

        if ($enabled) {
            if (!$this->foldModeExists($bugId, $userId)) {
                $query = 'INSERT INTO ' . db_get_table('imatic_bugnote_fold_mode')
                       . ' (bug_id, user_id, created_at) VALUES ('
                       . db_param() . ', ' . db_param() . ', ' . db_param() . ')';
                db_query($query, [$bugId, $userId, time()]);
            }
        } else {
            $query = 'DELETE FROM ' . db_get_table('imatic_bugnote_fold_mode')
                   . ' WHERE bug_id = '  . db_param()
                   . ' AND user_id = '   . db_param();
            db_query($query, [$bugId, $userId]);
        }

        $this->responseData = ['status' => 'success', 'enabled' => $enabled];
    }

    private function foldModeExists(int $bugId, int $userId): bool
    {
        $query       = 'SELECT id FROM ' . db_get_table('imatic_bugnote_fold_mode')
                     . ' WHERE bug_id = '  . db_param()
                     . ' AND user_id = '   . db_param();
        $queryResult = db_query($query, [$bugId, $userId]);
        return db_num_rows($queryResult) > 0;
    }

    private function getFoldMode(): void
    {
        $this->responseData = $this->fetchFoldMode();
    }

    /**
     * @return array{enabled: bool}
     */
    private function fetchFoldMode(): array
    {
        $userId = $this->getUserId();
        $bugId  = $this->data['bugId'] ?? null;

        $query       = 'SELECT id FROM ' . db_get_table('imatic_bugnote_fold_mode')
                     . ' WHERE bug_id = '  . db_param()
                     . ' AND user_id = '   . db_param();
        $queryResult = db_query($query, [$bugId, $userId]);

        return ['enabled' => db_num_rows($queryResult) > 0];
    }

    // --- Combined state ---

    /**
     * Everything the page needs on load in one request instead of four.
     * Each part has exactly the shape of the corresponding individual action
     * (get_highlights, get_collapsed, get_fold_mode, get_reactions).
     */
    private function getState(): void
    {
        $this->responseData = [
            'highlights' => $this->fetchHighlights(),
            'collapsed'  => $this->fetchCollapsed(),
            'fold_mode'  => $this->fetchFoldMode(),
            'reactions'  => $this->fetchReactions(),
        ];
    }

    public function sendJsonResponse(): void
    {
        header('Content-Type: application/json');
        echo json_encode($this->responseData);
    }

    /**
     * Read the result of the action without going through the HTTP response
     * (header() calls fail hard under phpunit's CLI SAPI). Used by tests only.
     */
    public function getResponseData()
    {
        return $this->responseData;
    }
}
