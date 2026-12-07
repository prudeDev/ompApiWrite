<?php

/**
 * @defgroup plugins_generic_ompApiWrite Books API Write Plugin
 */

/**
 * @file plugins/generic/ompApiWrite/index.php
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * @ingroup plugins_generic_ompApiWrite
 * @brief Wrapper for the Books API Write plugin.
 */
require_once('OmpApiWritePlugin.inc.php');

return new OmpApiWritePlugin();
