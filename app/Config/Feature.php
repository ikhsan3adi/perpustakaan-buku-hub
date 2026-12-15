<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

/**
 * Enable/disable backward compatibility breaking features.
 */
class Feature extends BaseConfig
{
    /**
     * Use improved new auto routing instead of the default legacy version.
     */
    public bool $autoRoutesImproved = false;

    /**
     * Use backward-compatible filter order (before filters in reverse order).
     */
    public bool $oldFilterOrder = false;

    /**
     * Treat a limit of 0 as "all records" (legacy behavior).
     */
    public bool $limitZeroAsAll = true;

    /**
     * Use strict locale negotiation.
     */
    public bool $strictLocaleNegotiation = false;
}
