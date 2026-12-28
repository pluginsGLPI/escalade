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

namespace GlpiPlugin\Escalade\Tests\Units;

use Group;
use CommonITILActor;
use CommonITILObject;
use Glpi\DBAL\QueryExpression;
use GlpiPlugin\Escalade\Tests\EscaladeTestCase;
use Group_Ticket;
use Log;
use Notification;
use NotificationTarget;
use PluginEscaladeHistory;
use PluginEscaladeNotification;
use QueuedNotification;
use Ticket;
use Ticket_Ticket;
use Ticket_User;
use User;

final class GroupEscalationTest extends EscaladeTestCase
{
    /**
     * Standard GLPI group assignment must remove previously assigned groups.
     */
    public function testStandardGroupAssignmentKeepsExistingGroups(): void
    {
        $this->initConfig([
            'remove_group' => 1,
            'show_history' => 1,
        ]);

        $group1 = $this->createGroup('standard_group_1_' . uniqid());
        $group2 = $this->createGroup('standard_group_2_' . uniqid());

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Standard group assignment regression test',
            'content' => '',
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group1->getID(),
                        'itemtype' => Group::class,
                    ],
                ],
            ],
        ]);

        $this->assertEquals(1, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'type' => CommonITILActor::ASSIGN,
        ]));

        // Simulate adding another group from the standard GLPI actors field.
        $this->createItem(Group_Ticket::class, [
            'tickets_id' => $ticket->getID(),
            'groups_id' => $group2->getID(),
            'type' => CommonITILActor::ASSIGN,
        ]);

        $this->assertEquals(1, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'type' => CommonITILActor::ASSIGN,
        ]));

        $this->assertEquals(0, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'groups_id' => $group1->getID(),
            'type' => CommonITILActor::ASSIGN,
        ]));

        $this->assertEquals(1, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'groups_id' => $group2->getID(),
            'type' => CommonITILActor::ASSIGN,
        ]));
    }

    /**
     * Without the opt-out flag, adding a technician group triggers the escalade
     * processing: the previously assigned technician is unassigned.
     */
    public function testGroupAssignmentWithoutOptOutRemovesTechnician(): void
    {
        $this->initConfig([
            'remove_tech'  => 1,
            'show_history' => 1,
        ]);

        $tech = getItemByTypeName(User::class, 'tech');
        $group = $this->createGroup('no_opt_out_group_' . uniqid());

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Group assignment without opt-out',
            'content' => '',
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $tech->getID(),
                        'itemtype' => 'User',
                    ],
                ],
            ],
        ]);

        $group_ticket = new Group_Ticket();
        $this->assertNotFalse($group_ticket->add([
            'tickets_id' => $ticket->getID(),
            'groups_id'  => $group->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]));

        $this->assertEquals(0, countElementsInTable(Ticket_User::getTable(), [
            'tickets_id' => $ticket->getID(),
            'users_id'   => $tech->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]));

        $this->assertEquals(1, countElementsInTable('glpi_plugin_escalade_histories', [
            'tickets_id' => $ticket->getID(),
        ]));
    }

    /**
     * A caller that assigns a technician group on its own can opt out of the
     * escalade processing with _plugin_escalade_rules_only: the technician stays
     * assigned and no escalation history entry is created.
     */
    public function testGroupAssignmentWithOptOutKeepsTechnician(): void
    {
        $this->initConfig([
            'remove_tech'  => 1,
            'show_history' => 1,
        ]);

        $tech = getItemByTypeName(User::class, 'tech');
        $group = $this->createGroup('opt_out_group_' . uniqid());

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Group assignment with opt-out',
            'content' => '',
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $tech->getID(),
                        'itemtype' => 'User',
                    ],
                ],
            ],
        ]);

        $group_ticket = new Group_Ticket();
        $this->assertNotFalse($group_ticket->add([
            'tickets_id'                  => $ticket->getID(),
            'groups_id'                   => $group->getID(),
            'type'                        => CommonITILActor::ASSIGN,
            '_plugin_escalade_rules_only' => true,
        ]));

        // The group is still linked to the ticket...
        $this->assertEquals(1, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'groups_id'  => $group->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]));

        // ... but escalade did not unassign the technician.
        $this->assertEquals(1, countElementsInTable(Ticket_User::getTable(), [
            'tickets_id' => $ticket->getID(),
            'users_id'   => $tech->getID(),
            'type'       => CommonITILActor::ASSIGN,
        ]));

        // ... and did not record an escalation.
        $this->assertEquals(0, countElementsInTable('glpi_plugin_escalade_histories', [
            'tickets_id' => $ticket->getID(),
        ]));
    }

    /**
     * A real Escalade reassignment must remove old groups while preserving
     * every previously assigned group in the visual assignment history.
     */
    public function testEscaladeReassignmentPreservesAllGroupsInHistory(): void
    {
        $this->initConfig([
            'remove_group' => 1,
            'show_history' => 1,
        ]);

        $group1 = $this->createGroup('history_group_1_' . uniqid());
        $group2 = $this->createGroup('history_group_2_' . uniqid());
        $group3 = $this->createGroup('history_group_3_' . uniqid());
        $group4 = $this->createGroup('history_destination_' . uniqid());

        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Multiple group history regression test',
            'content' => '',
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group1->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        // Add groups through the normal GLPI assignment mechanism.
        foreach ([$group2, $group3] as $group) {
            $this->createItem(Group_Ticket::class, [
                'tickets_id' => $ticket->getID(),
                'groups_id' => $group->getID(),
                'type' => CommonITILActor::ASSIGN,
            ]);
        }

        $group_ticket = new Group_Ticket();

        $this->assertEquals(1, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'type' => CommonITILActor::ASSIGN,
        ]));

        // Simulate the real Escalade button.
        $this->escalateWithTimelineButton($ticket, $group4, [
            'ticket_details' => [
                'id' => $ticket->getID(),
            ],
            'comment' => 'Regression test escalation',
        ]);

        // Only the destination group must remain assigned.
        $this->assertEquals(1, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
            'type' => CommonITILActor::ASSIGN,
        ]));

        $assigned_groups = $group_ticket->find([
            'tickets_id' => $ticket->getID(),
            'type' => CommonITILActor::ASSIGN,
        ]);

        $assigned_group = reset($assigned_groups);
        $this->assertEquals($group4->getID(), $assigned_group['groups_id']);

        // All groups involved in the reassignment must remain visible
        // in Escalade history.
        $history = new PluginEscaladeHistory();

        foreach ([$group1, $group2, $group3, $group4] as $group) {
            $this->assertGreaterThanOrEqual(
                1,
                count($history->find([
                    'tickets_id' => $ticket->getID(),
                    'groups_id' => $group->getID(),
                ])),
                sprintf(
                    'Group %d is missing from Escalade history',
                    $group->getID(),
                ),
            );
        }
    }

    /**
     * Multi-valued fields of the ticket form ("field[]", "field[key]") copied by climb.js
     * into ticket_details must reach the ticket update as arrays (ex: tags of the tag plugin).
     */
    public function testTimelineEscalationAppliesArrayTicketDetails(): void
    {
        $this->initConfig([
            'remove_group' => 1,
        ]);

        // Tickets and groups in the active entity: linking tickets requires rights on both of them
        $group1 = $this->createItem(Group::class, [
            'name'        => 'Array details group 1',
            'entities_id' => $this->getTestRootEntity(true),
        ]);
        $group2 = $this->createItem(Group::class, [
            'name'        => 'Array details group 2',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Escalated ticket with array details',
            'content'     => '',
            'entities_id' => $this->getTestRootEntity(true),
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group1->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);
        $linked_ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket linked during the escalation',
            'content'     => '',
            'entities_id' => $this->getTestRootEntity(true),
        ]);

        // Same structure as the "_link[...]" fields of the ticket form once parsed by PHP
        $this->escalateWithTimelineButton($ticket, $group2, [
            'ticket_details' => [
                '_link' => [
                    'itemtype_1' => Ticket::class,
                    'items_id_1' => $ticket->getID(),
                    'link'       => Ticket_Ticket::LINK_TO,
                    'itemtype_2' => Ticket::class,
                    'items_id_2' => $linked_ticket->getID(),
                ],
            ],
            'comment' => 'Escalation with array details',
        ]);

        $this->assertEquals(1, countElementsInTable(Ticket_Ticket::getTable(), [
            'tickets_id_1' => $ticket->getID(),
            'tickets_id_2' => $linked_ticket->getID(),
            'link'         => Ticket_Ticket::LINK_TO,
        ]));
    }

    public function testTechGroupAttributionUpdateTicket()
    {
        $this->initConfig([
            'use_assign_user_group'              => 1,
            'use_assign_user_group_creation'     => 0,
            'use_assign_user_group_modification' => 1,
            'remove_tech'                        => 1,
            'remove_group'                       => 1,
        ]);

        // Create two groups with users
        $user1 = getItemByTypeName(User::class, 'glpi');
        $this->createGroupAndAssignUsers($user1);

        $user2 = getItemByTypeName(User::class, 'tech');
        $group2 = $this->createGroupAndAssignUsers($user2);

        // Create ticket without technician
        $ticket = $this->createItem(
            Ticket::class,
            [
                'name' => 'Assign Group Escalation Test',
                'content' => '',
                '_actors' => [
                    'requester' => [
                        [
                            'items_id' => $user1->getID(),
                            'itemtype' => 'User',
                        ],
                    ],
                ],
            ],
        );

        // Check no group linked to the ticket
        $this->assertEquals(0, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
        ]));

        // Update ticket with a technician
        $this->updateItem(Ticket::class, $ticket->getID(), [
            '_actors' => [
                'requester' => [
                    [
                        'items_id' => $user1->getID(),
                        'itemtype' => 'User',
                    ],
                ],
                'assign' => [
                    [
                        'items_id' => $user2->getID(),
                        'itemtype' => 'User',
                    ],
                ],
            ],
        ]);

        $ticket_group2 = new Group_Ticket();
        // Check only one group linked to the ticket
        $this->assertEquals(1, countElementsInTable(Group_Ticket::getTable(), [
            'tickets_id' => $ticket->getID(),
        ]));

        $ticket_group2->getFromDBByCrit([
            'tickets_id' => $ticket->getID(),
        ]);
        // Check group assigned to the ticket
        $this->assertEquals($group2->getID(), $ticket_group2->fields['groups_id']);

        $ticket_user = new Ticket_User();
        // Check user assigned to the ticket
        $this->assertEquals(2, count($ticket_user->find(['tickets_id' => $ticket->getID()])));

        // Check requester
        $this->assertEquals(1, count($ticket_user->find(['tickets_id' => $ticket->getID(), 'users_id' => $user1->getID(), 'type' => CommonITILActor::REQUESTER])));

        // Check assign
        $this->assertEquals(1, count($ticket_user->find(['tickets_id' => $ticket->getID(), 'users_id' => $user2->getID(), 'type' => CommonITILActor::ASSIGN])));
    }

    private function testTechGroupAttributionProvider()
    {
        yield [
            'conf' => [
                'use_assign_user_group'              => 0,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 0,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 0,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 0,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 0,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 0,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 0,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 1,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 0,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 0,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 0,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 1,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 0,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 0,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 1,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 0,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 2,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 0,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 1,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 2,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 1,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 1,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 0,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 0,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 0,
                'remove_tech'                        => 1,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 0,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 0,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 0,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 1,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 0,
            ],
            'update_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 0,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 2,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 0,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 2,
                'group_ticket' => 1,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 1,
                'remove_group'                       => 0,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 2,
            ],
        ];

        yield [
            'conf' => [
                'use_assign_user_group'              => 2,
                'use_assign_user_group_creation'     => 1,
                'use_assign_user_group_modification' => 1,
                'remove_tech'                        => 1,
                'remove_group'                       => 1,
            ],
            'add_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
            'update_expected' => [
                'user_ticket' => 1,
                'group_ticket' => 1,
            ],
        ];
    }

    public function testTechGroupAttributionAddTicket()
    {
        $user1 = getItemByTypeName(User::class, 'glpi');
        $user2 = getItemByTypeName(User::class, 'tech');

        $group1 = $this->createGroupAndAssignUsers($user1);
        $group2 = $this->createGroupAndAssignUsers($user2);
        $group3 = $this->createGroupAndAssignUsers($user1);
        $group4 = $this->createGroupAndAssignUsers($user2);

        foreach ($this->testTechGroupAttributionProvider() as $provider) {
            $this->initConfig($provider['conf']);

            $ticket = $this->createItem(Ticket::class, [
                'name' => 'Assign Group Escalation Test',
                'content' => '',
                '_actors' => [
                    'assign' => [
                        [
                            'items_id' => $user1->getID(),
                            'itemtype' => 'User',
                        ],
                    ],
                ],
            ]);

            $this->assertEquals($provider['add_expected']['user_ticket'], countElementsInTable(Ticket_User::getTable(), ['tickets_id' => $ticket->getID(), 'type' => CommonITILActor::ASSIGN]));

            $group_ticket = new Group_Ticket();
            $this->assertEquals($provider['add_expected']['group_ticket'], countElementsInTable(Group_Ticket::getTable(), ['tickets_id' => $ticket->getID(), 'type' => CommonITILActor::ASSIGN]));

            if ($provider['conf']['use_assign_user_group_creation'] === 1) {
                $group = $group_ticket->getFromDBByCrit(['tickets_id' => $ticket->getID(), 'type' => CommonITILActor::ASSIGN]);
                $this->assertTrue($group);
                if ($provider['conf']['use_assign_user_group'] === 1) {
                    $this->assertEquals($group_ticket->fields['groups_id'], $group1->getID(), "Failed with config: " . json_encode($provider['conf']));
                }

                if ($provider['conf']['use_assign_user_group'] === 2) {
                    $this->assertEquals($group_ticket->fields['groups_id'], $group3->getID(), "Failed with config: " . json_encode($provider['conf']));
                }
            }

            $assign = [
                [
                    'items_id' => $user2->getID(),
                    'itemtype' => 'User',
                ],
                [
                    'items_id' => $user1->getID(),
                    'itemtype' => 'User',
                ],
            ];

            if (!empty($provider['conf']['use_assign_user_group_creation'])) {
                if ($provider['conf']['use_assign_user_group'] === 1) {
                    $assign[] = [
                        'items_id' => $group1->getID(),
                        'itemtype' => 'Group',
                    ];
                }

                if ($provider['conf']['use_assign_user_group'] === 2) {
                    $assign[] = [
                        'items_id' => $group3->getID(),
                        'itemtype' => 'Group',
                    ];
                }
            }

            $this->updateItem(
                Ticket::class,
                $ticket->getID(),
                [
                    '_actors' => [
                        'assign' => $assign,
                    ],
                ],
            );

            $this->assertEquals($provider['update_expected']['user_ticket'], countElementsInTable(Ticket_User::getTable(), ['tickets_id' => $ticket->getID(), 'type' => CommonITILActor::ASSIGN]), 'Failed with config: ' . json_encode($provider['conf']));
            $this->assertEquals($provider['update_expected']['group_ticket'], countElementsInTable(Group_Ticket::getTable(), ['tickets_id' => $ticket->getID(), 'type' => CommonITILActor::ASSIGN]), 'Failed with config: ' . json_encode($provider['conf']));

            if ($provider['conf']['use_assign_user_group_modification'] === 1) {
                if ($provider['conf']['use_assign_user_group'] === 1) {
                    $group = $group_ticket->getFromDBByCrit(['tickets_id' => $ticket->getID(), 'type' => CommonITILActor::ASSIGN, 'groups_id' => $group2->getID()]);
                    $this->assertTrue($group, 'Failed with config: ' . json_encode($provider['conf']));
                }

                if ($provider['conf']['use_assign_user_group'] === 2) {
                    $group = $group_ticket->getFromDBByCrit(['tickets_id' => $ticket->getID(), 'type' => CommonITILActor::ASSIGN, 'groups_id' => $group4->getID()]);
                    $this->assertTrue($group, 'Failed with config: ' . json_encode($provider['conf']));
                }
            }
        }
    }

    public function testHistory()
    {
        // Update escalade config
        $this->initConfig([
            'show_history' => 1,
        ]);

        $group1 = $this->createGroup();

        // Create ticket without technician
        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Assign Group Escalation Test',
            'content' => '',
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group1->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        $history = new PluginEscaladeHistory();
        $this->assertEquals(1, count($history->find(['tickets_id' => $ticket->getID(),])));
        $this->assertEquals(1, count($history->find(['tickets_id' => $ticket->getID(), 'groups_id' => $group1->getID()])));

        $group2 = $this->createGroup();

        $this->updateItem(Ticket::class, $ticket->getID(), [
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group2->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        $history = new PluginEscaladeHistory();
        $this->assertEquals(2, count($history->find(['tickets_id' => $ticket->getID()])));
        $this->assertEquals(1, count($history->find(['tickets_id' => $ticket->getID(), 'groups_id' => $group1->getID()])));
        $this->assertEquals(1, count($history->find(['tickets_id' => $ticket->getID(), 'groups_id' => $group2->getID()])));

        // Update escalade config
        $this->initConfig([
            'show_history' => 0,
        ]);

        $this->updateItem(Ticket::class, $ticket->getID(), [
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group1->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        $history = new PluginEscaladeHistory();
        $this->assertEquals(2, count($history->find(['tickets_id' => $ticket->getID()])));
        $this->assertEquals(1, count($history->find(['tickets_id' => $ticket->getID(), 'groups_id' => $group1->getID()])));
    }

    public function testStatusAfterEscalationIsNotAppliedOnTicketCreation(): void
    {
        $this->initConfig([
            'ticket_last_status' => CommonITILObject::WAITING,
        ]);

        $group = $this->createGroup('creation_escalation_group_' . uniqid());

        // Create a ticket that is assigned to a group right away.
        $ticket = $this->createItem(Ticket::class, [
            'name'    => 'Status after escalation on creation',
            'content' => 'content',
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));

        // A ticket created with an assigned group is simply "assigned".
        $this->assertEquals(CommonITILObject::ASSIGNED, (int) $ticket->fields['status']);

        // The core restores the "assigned" status at the end of the creation, so the final
        // status alone does not reveal the issue: check that the ticket never went through
        // the "status after an escalation" in its history.
        $this->assertEquals(
            0,
            countElementsInTable(Log::getTable(), [
                'itemtype'         => Ticket::class,
                'items_id'         => $ticket->getID(),
                'id_search_option' => 12, // status
                'new_value'        => CommonITILObject::WAITING,
            ]),
            'The "status after an escalation" option must not be applied on ticket creation',
        );
    }

    public function testStatusAfterEscalationIsAppliedOnRealEscalation(): void
    {
        $this->initConfig([
            'ticket_last_status' => CommonITILObject::WAITING,
        ]);

        $group1 = $this->createGroup('real_escalation_group_1_' . uniqid());
        $group2 = $this->createGroup('real_escalation_group_2_' . uniqid());

        // Create a ticket assigned to the first group (creation, not an escalation).
        $ticket = $this->createItem(Ticket::class, [
            'name'    => 'Status after real escalation',
            'content' => 'content',
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group1->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertNotEquals(CommonITILObject::WAITING, (int) $ticket->fields['status']);

        // Escalate the existing ticket to a second group: this IS an escalation,
        // so the configured status must now be applied.
        $this->updateItem(Ticket::class, $ticket->getID(), [
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group2->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertEquals(
            CommonITILObject::WAITING,
            (int) $ticket->fields['status'],
            'The "status after an escalation" option must be applied on a real escalation',
        );
    }

    // The "Group in charge of the ticket" target only notifies the newly assigned group on escalation.
    public function testStandardGroupNotification()
    {
        global $CFG_GLPI, $DB;

        $this->initConfig([
            'use_assign_user_group'              => 1,
            'use_assign_user_group_creation'     => 0,
            'use_assign_user_group_modification' => 1,
            'remove_tech'                        => 1,
            'remove_group'                       => 1,
            'show_history' => 1,
        ]);

        // Enable notifications for the test
        $CFG_GLPI['use_notifications'] = true;
        $CFG_GLPI['notifications_mailing'] = true;

        // Disable all notifications first
        $DB->update(Notification::getTable(), ['is_active' => false], [new QueryExpression('true')]);

        // Enable only the "assign group" notification
        $notification = new Notification();
        if (!$notification->getFromDBByCrit(['itemtype' => 'Ticket', 'event' => 'assign_group'])) {
            $this->markTestSkipped('assign_group notification not found');
        }

        $this->assertTrue($notification->update(['id' => $notification->getID(), 'is_active' => 1]));


        // Set notification targets to "Group in charge of the ticket"
        $DB->delete(NotificationTarget::getTable(), ['notifications_id' => $notification->getID()]);
        $this->createItem(NotificationTarget::class, [
            'notifications_id' => $notification->getID(),
            'items_id'         => Notification::ASSIGN_GROUP,
            'type'             => Notification::USER_TYPE,
        ]);

        [$user1, $user2, $user3, $user4] = $this->createItems(User::class, [
            ['name' => 'User 1_' . uniqid(), '_useremails' => [-1 => 'user1_' . uniqid() . '@example.com']],
            ['name' => 'User 2_' . uniqid(), '_useremails' => [-1 => 'user2_' . uniqid() . '@example.com']],
            ['name' => 'User 3_' . uniqid(), '_useremails' => [-1 => 'user3_' . uniqid() . '@example.com']],
            ['name' => 'User 4_' . uniqid(), '_useremails' => [-1 => 'user4_' . uniqid() . '@example.com']],
        ]);

        // Create two groups with users
        $group1 = $this->createGroupAndAssignUsers([$user1, $user2], 'test_standard_group_1_' . uniqid());
        $group2 = $this->createGroupAndAssignUsers([$user3, $user4], 'test_standard_group_2_' . uniqid());

        // Create a ticket assigned to the first group
        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Test notification standard',
            'content' => 'Contenu de test',
            'entities_id' => $this->getTestRootEntity(true),
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group1->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        // Clear the notification queue again
        $this->cleanQueuedNotifications();

        // Escalate the ticket to the second group
        $this->updateItem(
            Ticket::class,
            $ticket->getID(),
            [
                'id' => $ticket->getID(),
                '_actors' => [
                    'assign' => [
                        [
                            'items_id' => $group2->getID(),
                            'itemtype' => 'Group',
                        ],
                    ],
                ],
            ],
        );

        // Check notifications
        $queued = new QueuedNotification();
        $notifications = $queued->find();

        // Get the list of notification recipients (emails)
        $notification_recipients = [];
        foreach ($notifications as $notif) {
            $notification_recipients[] = $notif['recipient'];
        }

        // Only the new group's users should be notified; the old group was removed.
        $group1_user_emails = [$this->getItemEmail($user1), $this->getItemEmail($user2)];
        $group2_user_emails = [$this->getItemEmail($user3), $this->getItemEmail($user4)];

        $group1_notified = false;
        $group2_notified = false;

        foreach ($group1_user_emails as $email) {
            if (in_array($email, $notification_recipients)) {
                $group1_notified = true;
                break;
            }
        }

        foreach ($group2_user_emails as $email) {
            if (in_array($email, $notification_recipients)) {
                $group2_notified = true;
                break;
            }
        }

        $this->assertFalse($group1_notified, "A user from the removed group should not receive a notification");
        $this->assertTrue($group2_notified, "No user from the new group received a notification");
    }

    /**
     * Test that the "Last group escalated in the ticket" target
     * only sends notifications to users of the last escalated group
     */
    public function testLastEscalatedGroupNotification()
    {
        global $CFG_GLPI, $DB;

        $this->initConfig([
            'use_assign_user_group'              => 1,
            'use_assign_user_group_creation'     => 0,
            'use_assign_user_group_modification' => 1,
            'remove_tech'                        => 1,
            'remove_group'                       => 1,
            'show_history' => 1,
        ]);

        // Enable notifications for the test
        $CFG_GLPI['use_notifications'] = true;
        $CFG_GLPI['notifications_mailing'] = true;

        // Disable all notifications first
        $DB->update(Notification::getTable(), ['is_active' => false], [new QueryExpression('true')]);

        // Enable only the "assign group" notification
        $notification = new Notification();
        if (!$notification->getFromDBByCrit(['itemtype' => 'Ticket', 'event' => 'assign_group'])) {
            $this->markTestSkipped('assign_group notification not found');
        }

        $this->assertTrue($notification->update(['id' => $notification->getID(), 'is_active' => 1]));

        // Add our new target
        $this->setNotificationTargets(
            $notification->fields['id'],
            [
                PluginEscaladeNotification::NTRGT_TICKET_LAST_ESCALADE_GROUP,
            ],
        );

        [$user1, $user2, $user3, $user4] = $this->createItems(User::class, [
            ['name' => 'User 1_' . uniqid(), '_useremails' => [-1 => 'user1_' . uniqid() . '@example.com']],
            ['name' => 'User 2_' . uniqid(), '_useremails' => [-1 => 'user2_' . uniqid() . '@example.com']],
            ['name' => 'User 3_' . uniqid(), '_useremails' => [-1 => 'user3_' . uniqid() . '@example.com']],
            ['name' => 'User 4_' . uniqid(), '_useremails' => [-1 => 'user4_' . uniqid() . '@example.com']],
        ]);

        // Create two groups with users
        $group1 = $this->createGroupAndAssignUsers([$user1, $user2], 'test_escalated_group_1_' . uniqid());
        $group2 = $this->createGroupAndAssignUsers([$user3, $user4], 'test_escalated_group_2_' . uniqid());

        // Create a ticket assigned to the first group
        $ticket = $this->createItem(Ticket::class, [
            'name' => 'Test notification escalade',
            'content' => 'Contenu de test',
            'entities_id' => $this->getTestRootEntity(true),
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group1->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        // Clear the notification queue
        $this->cleanQueuedNotifications();

        // Escalate the ticket to the second group using the same method as the standard test
        // This should trigger the assign_group notification event
        $this->updateItem(Ticket::class, $ticket->getID(), [
            '_actors' => [
                'assign' => [
                    [
                        'items_id' => $group2->getID(),
                        'itemtype' => 'Group',
                    ],
                ],
            ],
        ]);

        // Check notifications
        $queued = new QueuedNotification();
        $notifications = $queued->find();

        // Get the list of notification recipients (emails)
        $notification_recipients = [];
        foreach ($notifications as $notif) {
            $notification_recipients[] = $notif['recipient'];
        }

        // Check that only users from the last group received notifications
        $group1_user_emails = [$this->getItemEmail($user1), $this->getItemEmail($user2)];
        $group2_user_emails = [$this->getItemEmail($user3), $this->getItemEmail($user4)];

        // Check if users from group 1 received a notification
        $group1_notified = false;
        foreach ($group1_user_emails as $email) {
            if (in_array($email, $notification_recipients)) {
                $group1_notified = true;
                break;
            }
        }

        // Check if users from group 2 received a notification
        $group2_notified = false;
        foreach ($group2_user_emails as $email) {
            if (in_array($email, $notification_recipients)) {
                $group2_notified = true;
                break;
            }
        }

        $this->assertFalse($group1_notified, "Users from the original group should not receive a notification");
        $this->assertTrue($group2_notified, "Users from the new group should receive a notification");
    }
}
