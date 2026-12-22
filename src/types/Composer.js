/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * @typedef LocalAttachment - one attachment in the composer, before the post goes out
 * @property {?File} file - the file being uploaded; null for one picked from Files, the picture library or a re-draft
 * @property {string} [path] - what it is called in the preview when it has no file: a path or a title
 * @property {string} [slug] - which picture of the library it is, for one attached from there
 * @property {?import('./Mastodon.js').MediaAttachment} data - the server's answer once it is stored; null while it uploads or when it failed
 * @property {boolean} failed - the upload was refused
 * @property {boolean} [tooLarge] - it was refused for its size, so trying again cannot help
 * @property {string} [description] - the alt text as typed
 * @property {string} [saved] - the alt text the server already holds, so an unchanged one is not written again
 * @property {?import('../utils/focalPoint.js').FocalPoint} [focus] - the focal point; absent until one is set
 * @property {string} [filter] - the picture filter chosen, 'none' or absent for the picture as it was
 * @property {string} [bakedFilter] - the filter `data` was uploaded with, absent for none; the filter is baked in as the post is sent
 * @property {?import('./Mastodon.js').MediaAttachment} [unfiltered] - the upload made on attaching, kept once a filtered copy has replaced it
 * @property {boolean} [checking] - kept in a draft and not yet confirmed by the server since; the post waits for it
 * @property {boolean} [fetching] - its file is being fetched for a filter; the post waits for it
 * @property {string} [objectUrl] - the object URL of a file fetched after it was attached, for the filter swatches
 */

/**
 * What the composer is writing: its words, what it answers and quotes, and the
 * state of the composables that hold the rest.
 *
 * @typedef {{
 *   statusText: import('vue').Ref<string>,
 *   replyTo: import('vue').Ref<object|null>,
 *   quoteOf: import('vue').Ref<object|null>,
 * } & ReturnType<typeof import('../composables/useComposerAttachments.js').useComposerAttachments>
 *   & ReturnType<typeof import('../composables/useComposerCard.js').useComposerCard>
 *   & ReturnType<typeof import('../composables/useComposerFields.js').useComposerFields>
 *   & ReturnType<typeof import('../composables/useComposerSchedule.js').useComposerSchedule>} ComposerPost
 */

export {}
