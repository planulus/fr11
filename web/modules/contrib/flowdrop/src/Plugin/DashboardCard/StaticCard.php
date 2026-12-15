<?php

declare(strict_types=1);

namespace Drupal\flowdrop\Plugin\DashboardCard;

use Drupal\flowdrop\Dashboard\DashboardCardBase;

/**
 * A dashboard card that is entirely described by its declaration.
 *
 * The default plugin class. Covers every card that is just a labelled link to a
 * route — settings forms, bundle listings, task shortcuts — which is most of
 * them. Declaring one takes no PHP:
 *
 * @code
 * mymodule.thing:
 *   sections: [flowdrop.configure]
 *   title: 'Thing'
 *   description: 'Configure the thing'
 *   route_name: mymodule.thing_settings
 *   icon: settings
 *   weight: 40
 * @endcode
 */
final class StaticCard extends DashboardCardBase {

}
