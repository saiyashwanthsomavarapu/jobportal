<?php

function countryFlag(?string $country): string
{
    $src = match (strtolower(trim((string)$country))) {
        'united states', 'usa', 'us' => SITE_URL . '/flags/us.svg',
        'canada' => SITE_URL . '/flags/canada.svg',
        'india' => SITE_URL . '/flags/india.svg',
        'mexico' => SITE_URL . '/flags/mexico.svg',
        default => '',
    };

    if (!$src) {
        return '<span class="inline-flex h-[15px] w-[22px] items-center justify-center rounded-sm border border-base-300 bg-base-200 text-[10px] text-base-content/50">--</span>';
    }

    return '<img class="inline-block rounded-sm border border-base-300 object-cover align-middle" src="' . e($src) . '" width="22" height="15" alt="' . e((string)$country) . ' flag" loading="lazy" style="display:inline-block;width:22px;min-width:22px;height:15px;object-fit:cover;vertical-align:middle">';
}
