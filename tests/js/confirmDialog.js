/*!
 * SPDX-FileCopyrightText: 2026 Aloha Social contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import ConfirmDialog from '../../src/components/admin/ConfirmDialog.vue'

/**
 * Presses the button that goes ahead. Emitting `confirm` instead would leave
 * out the closing that comes with it.
 *
 * @param {object} wrapper the component that asks
 */
export function pressConfirm(wrapper) {
	wrapper.findComponent(ConfirmDialog).findComponent({ name: 'NcDialog' }).props('buttons')[1].callback()
}
