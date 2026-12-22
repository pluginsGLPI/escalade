<?php

/**
 * -------------------------------------------------------------------------
 * Escalade plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of Escalade.
 *
 * Escalade is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * Escalade is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Escalade. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2015-2023 by Escalade plugin team.
 * @license   GPLv2 https://www.gnu.org/licenses/gpl-2.0.html
 * @link      https://github.com/pluginsGLPI/escalade
 * -------------------------------------------------------------------------
 */

Session::checkRight(Config::$rightname, READ);

Html::header(
    __s('Escalade (End Of Life)', 'escalade'),
    '',
    'config',
    'plugin',
);

<<<<<<< HEAD:front/eol_info.php
(new PluginEscaladeEOLInfo())->showForm();

Html::footer();
=======
// Read-only endpoint: release the session lock so that other requests are not serialized behind it.
Session::writeClose();

PluginEscaladeHistory::showCentralList();
>>>>>>> 0992a40 (fix(core): Improve performance of the ticket form, the escalation history popup and the central Group View (#533)):ajax/central.php
