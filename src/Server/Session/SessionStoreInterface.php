<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Session;

use Mcp\Server\Exception\SessionStoreException;
use Symfony\Component\Uid\Uuid;

/**
 * @author Kyrian Obikwelu <koshnawaza@gmail.com>
 */
interface SessionStoreInterface
{
    /**
     * Check if a session exists.
     *
     * @param Uuid $id the session id
     *
     * @return bool true if the session exists, false otherwise
     *
     * @throws SessionStoreException if the store cannot be reached
     */
    public function exists(Uuid $id): bool;

    /**
     * Read session data.
     *
     * Returns an encoded string of the read data.
     * If nothing was read, it must return false.
     *
     * @param Uuid $id the session id to read data for
     *
     * @throws SessionStoreException if the store cannot be reached
     */
    public function read(Uuid $id): string|false;

    /**
     * Write session data.
     *
     * @param Uuid   $id   the session id
     * @param string $data the encoded session data
     *
     * @throws SessionStoreException if the store cannot be reached
     */
    public function write(Uuid $id, string $data): bool;

    /**
     * Destroy a session.
     *
     * @param Uuid $id The session ID being destroyed.
     *                 The return value (usually TRUE on success, FALSE on failure).
     *
     * @throws SessionStoreException if the store cannot be reached
     */
    public function destroy(Uuid $id): bool;

    /**
     * Cleanup old sessions
     * Sessions that have not updated for
     * the configured TTL will be removed.
     *
     * @return Uuid[]
     */
    public function gc(): array;
}
