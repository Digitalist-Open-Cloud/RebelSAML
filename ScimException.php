<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML;

/**
 * A request SCIM refuses: the code is the HTTP status of the answer.
 */
class ScimException extends \Exception
{
    public function __construct(string $detail, int $status, public string $scimType = '')
    {
        parent::__construct($detail, $status);
    }
}
