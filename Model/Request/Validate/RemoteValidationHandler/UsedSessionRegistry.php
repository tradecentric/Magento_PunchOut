<?php
declare(strict_types=1);

namespace Punchout2Go\Punchout\Model\Request\Validate\RemoteValidationHandler;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\DuplicateException;

/**
 * CN-1635: records each PunchOut session id (pos) the first time it starts a
 * session, so the same pos can't be used again. A pos leaked after the buyer
 * logged in (redirect URL, cookie, Referer) is then already spent.
 *
 * Only a hash of the pos is stored.
 */
class UsedSessionRegistry
{
    const TABLE = 'punchout_used_session';

    /**
     * @var ResourceConnection
     */
    protected $resource;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    /**
     * Mark the pos as used. Returns false if it was already used.
     * Atomic: two requests racing with the same pos can't both succeed.
     *
     * @param string $pos
     * @return bool
     */
    public function claim(string $pos): bool
    {
        $connection = $this->resource->getConnection();
        try {
            $connection->insert(
                $this->resource->getTableName(self::TABLE),
                // Gateway matches session ids case-insensitively, so ABC123 and abc123
                // are the same session and must count as the same use.
                ['pos_hash' => hash('sha256', strtolower($pos))]
            );
        } catch (DuplicateException $e) {
            return false;
        }
        return true;
    }
}
