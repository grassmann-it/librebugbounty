<?php

namespace App;

final class AppInfo
{
    public const NAME = 'LibreBugBounty';
    public const VERSION = '2.3.0';
    public const RELEASE_NAME = 'Officina';
    public const AUTHOR = 'Tom Graßmann IT+Media';
    public const HOMEPAGE = 'https://grassmann-it.de/';
    public const FLICKR_URL = 'https://flickr.com/photos/tkoschka/';
    public const DONATION_URL = 'https://www.paypal.com/donate/?hosted_button_id=5BR4MK748PDSQ';
    public const OPENBUGBOUNTY_PROFILE = 'grassmann-it';
    public const OPENBUGBOUNTY_URL = 'https://www.openbugbounty.org/researchers/grassmann-it/';
    private const REPOSITORY_SLUG = 'grassmann-it/librebugbounty';
    public const REPOSITORY = 'https://github.com/'.self::REPOSITORY_SLUG;
    public const CHANGELOG_URL = self::REPOSITORY.'/blob/HEAD/CHANGELOG.md';
    public const LATEST_RELEASE_API_URL = 'https://api.github.com/repos/'.self::REPOSITORY_SLUG.'/releases/latest';
    public const LICENSE = 'GPL-3.0-or-later';

    private function __construct()
    {
    }
}
