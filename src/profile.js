/*!
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Registers the section on Nextcloud's profile pages. Nextcloud loads this on
 * every profile page, for every visitor, so the section itself is a chunk that
 * is fetched when the reader gets near it.
 */

import { prepareChunkLoading } from './services/lazyMount.js'
import { defineProfileSectionElement } from './services/profileSectionElement.js'
import { registerProfileSection } from './services/profileSections.js'

prepareChunkLoading()

const profileSectionTagName = 'social-profile-section'

defineProfileSectionElement(
	profileSectionTagName,
	() => import(/* webpackChunkName: "profile-section" */'./profileSection.js'),
)

// `ProfileSections` is created by the Profile app's module entry, which runs
// after this classic Social entry. Register on its first assignment so the
// Profile page's initial read sees Social before it mounts.
const profileNamespace = window.OCA?.Profile ?? (window.OCA.Profile = {})
registerProfileSection(profileNamespace, {
	id: 'social-profile-section',
	order: 0,
	tagName: profileSectionTagName,
})
