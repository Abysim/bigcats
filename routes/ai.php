<?php

use App\Mcp\Servers\SiteServer;
use Laravel\Mcp\Facades\Mcp;

// MCP server behind a bearer token (MCP_API_TOKEN). Claude reaches it through the gateway on bot.abysim.com
// (https://bot.abysim.com/mcp-site), which does the claude.ai OAuth and forwards each call here: the host's firewall
// drops claude.ai's own requests. The throttle (per IP) runs first, so a flood of bad tokens can't fill the log.
Mcp::web('/mcp', SiteServer::class)->middleware(['throttle:120,1', 'api.token:mcp']);
