<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Server\Session\Fixture;

use Mcp\Server\Session\InMemorySessionStore;
use Symfony\Component\Uid\Uuid;

/**
 * A session store that declines writes while told to, as a full or read-only backend does.
 */
final class RejectingWriteSessionStore extends InMemorySessionStore
{
    public bool $rejectWrites = false;
    public bool $throwOnWrite = false;

    public function write(Uuid $id, string $data): bool
    {
        if ($this->rejectWrites && $this->throwOnWrite) {
            throw new \RuntimeException('storage is gone');
        }

        if ($this->rejectWrites) {
            return false;
        }

        return parent::write($id, $data);
    }
}
