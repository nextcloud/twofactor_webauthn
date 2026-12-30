<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TwoFactorWebauthn\Event;

enum DeviceAction: string {
	case Added = 'added';
	case Removed = 'removed';
	case Enabled = 'enabled';
	case Disabled = 'disabled';
}
