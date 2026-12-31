/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Draft files as the other Aloha Social apps write them. */

export const ID = '0F9B8F8E-3C1A-4C55-9A43-1D6F8C1B2A10'
export const OTHER_ID = '6F9619FF-8B86-D011-B42D-00C04FC964FF'

/** every field the Apple app writes for a plain post */
const APPLE_DRAFT = {
	attachmentsLeftOnDevice: 0,
	idempotencyKey: 'E621E1F8-C36C-495A-93FC-0C247A3E6E5F',
	isConflictCopy: false,
	marksAsAIGenerated: false,
	pollHideTotals: false,
	pollMultiple: false,
	pollOptions: [],
	sensitive: false,
	spoilerText: '',
	text: 'From the phone',
	threadIndex: 0,
	threadPosition: 0,
	threadSegments: [],
	uploadedMediaIDs: [],
	visibility: 'public',
}

/**
 * @param {object} [draft] what differs from a plain post
 * @param {object} [file] what differs around it
 * @return {string} the file, as `JSONEncoder` with sorted keys writes it
 */
export function appleFile(draft = {}, file = {}) {
	return JSON.stringify({
		draft: { ...APPLE_DRAFT, ...draft },
		format: 1,
		id: ID,
		updatedAt: '2027-01-15T08:00:00.123Z',
		...file,
	}, null, 2)
}

/** a thread with its settings, as the Apple app keeps one */
export const APPLE_THREAD = {
	text: 'One',
	threadSegments: ['Two', 'Three'],
	threadGroupID: '9C0E1F7A-52C0-4B0E-8E55-0B1F7E1C2D3A',
	quotePolicy: 'followers',
	pollHideTotals: true,
}

/** a draft of the Android app: optional fields may be null, and it keeps fields it does not know */
export const ANDROID_FILE = `{
  "draft": {
    "attachmentsLeftOnDevice": 1,
    "cardBackgroundID": null,
    "fieldOfTomorrow": { "a": [1, 2] },
    "idempotencyKey": "${ID}",
    "inReplyToID": "115000000000000042",
    "language": "de",
    "marksAsAIGenerated": true,
    "pollExpiresIn": 3600,
    "pollMultiple": true,
    "pollOptions": ["Yes", "No"],
    "scheduledAt": "2027-02-01T10:00:00.500Z",
    "sensitive": true,
    "spoilerText": "Spoilers",
    "text": "First",
    "threadSegments": [],
    "uploadedMediaIDs": ["109"],
    "videoTitle": "Sunset",
    "visibility": "unlisted"
  },
  "format": 1,
  "id": "${ID}",
  "updatedAt": "2027-01-15T08:00:00.123Z"
}`

/** a draft of the desktop app, which keeps its own notes under `desktop` */
export const QT_FILE = `{
    "draft": {
        "attachmentsLeftOnDevice": 0,
        "desktop": {
            "extra": { "window": "compact" },
            "media": [{ "description": "A bird", "id": "109" }]
        },
        "idempotencyKey": "${ID}",
        "quotedID": "77",
        "text": "From the desk",
        "uploadedMediaIDs": ["109"],
        "visibility": "private"
    },
    "format": 1,
    "id": "${ID}",
    "updatedAt": "2027-01-15T08:00:00.000Z"
}
`
