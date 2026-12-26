<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

use Piwik\Container\StaticContainer;
use Piwik\Log\LoggerInterface;

class Tasks extends \Piwik\Plugin\Tasks
{
    public function schedule()
    {
        $this->daily('refreshIdpMetadata');
    }

    public function refreshIdpMetadata(): void
    {
        TestRun::forget();
        try {
            (new Idp(new SystemSettings()))->refresh();
        } catch (\Exception $e) {
            // The saved values keep working; the status page shows a certificate that runs out.
            StaticContainer::get(LoggerInterface::class)->warning('RebelSAML: the metadata was not refreshed: {reason}', ['reason' => $e->getMessage()]);
        }
    }
}
