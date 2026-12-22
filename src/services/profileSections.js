/*!
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Register a Social section with the Nextcloud Profile app. The Profile app
 * creates its `ProfileSections` registry just before mounting and reads it
 * during the mount, after this classic script has run and too soon for any
 * deferral, so the registry's first assignment is intercepted and the section
 * registered synchronously. An existing registry is used at once.
 *
 * @param {{ProfileSections?: {registerSection?: (section: object) => void}}} profile the `OCA.Profile` namespace
 * @param {object} section section descriptor accepted by `registerSection`
 * @return {boolean} whether registration is immediate or has been queued
 */
export function registerProfileSection(profile, section) {
	if (profile.ProfileSections?.registerSection) {
		profile.ProfileSections.registerSection(section)
		return true
	}

	const descriptor = Object.getOwnPropertyDescriptor(profile, 'ProfileSections')
	if (descriptor && descriptor.configurable === false) {
		return false
	}

	let registry
	Object.defineProperty(profile, 'ProfileSections', {
		configurable: true,
		enumerable: descriptor?.enumerable ?? true,
		get: () => registry,
		set(value) {
			// an ordinary data property again, as the Profile app expects
			Object.defineProperty(profile, 'ProfileSections', {
				configurable: true,
				enumerable: descriptor?.enumerable ?? true,
				writable: true,
				value,
			})
			registry = value
			value?.registerSection?.(section)
		},
	})

	return true
}
