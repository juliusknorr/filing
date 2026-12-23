// SPDX-FileCopyrightText: 2026 Julius Knorr
// SPDX-License-Identifier: AGPL-3.0-or-later
import { execFileSync } from 'node:child_process'
import test from 'node:test'

test('Mail filters attachments, checks subscriptions and remembers filed content', () => {
	execFileSync('php', ['-d', 'zend.assertions=1', '-d', 'assert.exception=1', 'tests/mail.php'])
})
