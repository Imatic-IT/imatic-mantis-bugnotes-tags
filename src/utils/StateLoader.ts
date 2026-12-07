import { NoteSettings } from './utils';
import { Reaction } from './ReactionIconManager';

/**
 * Everything the bugnote UI needs on page load, as returned by the
 * get_state action. Each part has the shape of the corresponding individual
 * action (get_highlights, get_collapsed, get_fold_mode, get_reactions).
 */
export interface BugnoteState {
    highlights: string[];
    collapsed: string[];
    fold_mode: { enabled: boolean };
    reactions: Reaction[];
}

export const EMPTY_STATE: BugnoteState = {
    highlights: [],
    collapsed: [],
    fold_mode: { enabled: false },
    reactions: [],
};

/**
 * Load the whole page state with one request (instead of one request per
 * read action). Any failure degrades to the empty state, so the page still
 * renders - just without saved/collapsed/reaction data.
 */
export async function loadBugnoteState(settings: NoteSettings): Promise<BugnoteState> {
    try {
        const response = await fetch(settings.url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                action: settings.actions.get_state || 'get_state',
                bugId: settings.bugId,
                csrfToken: settings.csrfToken,
            }),
        });
        if (!response.ok) {
            console.error(`Error fetching bugnote state: ${response.status} ${response.statusText}`);
            return { ...EMPTY_STATE };
        }
        return normalizeState(await response.json());
    } catch (e) {
        console.error(e);
        return { ...EMPTY_STATE };
    }
}

function normalizeState(data: unknown): BugnoteState {
    const d = (data && typeof data === 'object' ? data : {}) as Partial<BugnoteState>;
    return {
        highlights: Array.isArray(d.highlights) ? d.highlights : [],
        collapsed: Array.isArray(d.collapsed) ? d.collapsed : [],
        fold_mode: { enabled: d.fold_mode?.enabled === true },
        reactions: Array.isArray(d.reactions) ? d.reactions : [],
    };
}
