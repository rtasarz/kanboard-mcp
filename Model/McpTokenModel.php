<?php

namespace Kanboard\Plugin\ModelContextProtocol\Model;

use Kanboard\Core\Base;

/**
 * MCP Token Model
 *
 * @package  Kanboard\Plugin\ModelContextProtocol\Model
 * @author   Plugin Author
 */
class McpTokenModel extends Base
{
    const TABLE = 'mcp_tokens';
    
    /**
     * Get current token
     */
    public function getCurrentToken()
    {
        return $this->db->table(self::TABLE)
            ->eq('is_active', 1)
            ->findOneColumn('token');
    }
    
    /**
     * Validate token
     */
    public function validateToken($token)
    {
        if (empty($token) || ! is_string($token)) {
            return false;
        }

        $activeTokens = $this->db->table(self::TABLE)
            ->eq('is_active', 1)
            ->findAllByColumn('token');

        foreach ($activeTokens as $activeToken) {
            if (hash_equals((string) $activeToken, $token)) {
                return true;
            }
        }

        return false;
    }

    public function getUserIdByToken($token)
    {
        if (empty($token)) {
            return 0;
        }

        $userId = $this->db->table(self::TABLE)
            ->eq('token', $token)
            ->eq('is_active', 1)
            ->findOneColumn('user_id');

        return (int) $userId;
    }
    
    /**
     * Generate new token
     */
    public function generateToken()
    {
        // Deactivate existing tokens
        $this->db->table(self::TABLE)
            ->update(['is_active' => 0]);
        
        // Generate new token
        $token = bin2hex(random_bytes(32));
        
        return $this->db->table(self::TABLE)->persist([
            'token' => $token,
            'is_active' => 1,
            'created_at' => time(),
            'user_id' => (int) $this->userSession->getId(),
        ]);
    }
    
    /**
     * Check if token exists
     */
    public function tokenExists()
    {
        return $this->db->table(self::TABLE)
            ->eq('is_active', 1)
            ->exists();
    }
} 