<?php
/**
 * Beyond Bot
 *
 * @copyright (c) 2026 Seth Morrow
 * @license GNU General Public License, version 2 (GPL-2.0-only)
 */

namespace sethmorrow\beyondbot\core;

/**
 * GitHub did not do what was asked (1.2.0). The message is for the admin
 * and never holds the token; the status says whether the request may
 * have worked after all (no answer, a server error, an answer that made
 * no sense), in which case an issue may exist and is looked up before a
 * second is opened.
 */
class github_failure extends \RuntimeException
{
	public int $status;

	public function __construct(string $message, int $status = -1)
	{
		parent::__construct($message);
		$this->status = $status;
	}

	/** True when the request may have been carried out even so. */
	public function unsure(): bool
	{
		return $this->status === 0 || $this->status >= 500 || ($this->status >= 200 && $this->status < 300);
	}
}
