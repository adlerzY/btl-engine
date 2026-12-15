<?php
defined('ABSPATH') || exit;

// WooCommerce catalog resolvers can use session values within this request.
final class BTL_Sandbox_Woo_Session extends WC_Session
{
    public function has_session(): bool
    {
        return false;
    }

    public function get_session_data(): array
    {
        return $this->_data;
    }
}
