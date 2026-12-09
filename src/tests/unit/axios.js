/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import axios from '@nextcloud/axios'

const originalAdapter = axios.defaults.adapter

/**
 * Answer every request with the handler's result, or fail it if the handler throws
 *
 * @param {Function} handler gets the request config and returns the response data
 */
export function mockRequests(handler) {
	axios.defaults.adapter = async (config) => ({
		data: await handler(config),
		status: 200,
		statusText: 'OK',
		headers: {},
		config,
	})
}

/**
 * Restore the real adapter
 */
export function restoreRequests() {
	axios.defaults.adapter = originalAdapter
}
