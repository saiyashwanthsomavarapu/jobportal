<?php
ob_start();

ini_set('display_errors', 0);
ini_set('LOG_errors', 1);
error_reporting(E_ALL);

require_once __DIR__ . '/admin/config.php';

$pdo = db();

// Get slug from URL
$slug = $_GET['slug'] ?? '';
if (!$slug) {
    header('Location: https://www.accelonconsulting.com/careerportal');
    exit;
}

$stmt = $pdo->prepare("
    SELECT j.*, a.name AS posted_by, REGEXP_REPLACE(j.client_code, '[^0-9]', '') AS client_code
    FROM jobs j
    LEFT JOIN admin_users a ON a.id = j.created_by
    WHERE j.slug = ? AND j.status IN ('published', 'closed')
    LIMIT 1
");
$stmt->execute([$slug]);
$job = $stmt->fetch();

if (!$job) {
    http_response_code(404);
    echo require_once __DIR__ . '/404.php';
    exit;
}

$jobCodeForForm = preg_replace('/\D+/', '', (string)($job['client_code'] ?? ''));
$applyCountryValue = trim((string)($job['country'] ?? ''));
$applyCountry = strtolower(trim((string)($job['country'] ?? '')));
$applyCountryFormValue = match ($applyCountry) {
    'usa', 'us', 'united states' => 'United States',
    'canada' => 'Canada',
    'mexico' => 'Mexico',
    'india' => 'India',
    default => $applyCountryValue,
};
$applyFormBaseUrl = match ($applyCountry) {
    'india' => 'https://forms.acceloninc.com/accelon/form/IndiaApplications/formperma/lGBbHQE9VsXiRO0T_Hm94G-xkt7tJC_G5B8SUahKPeM',
    default => 'https://forms.acceloninc.com/accelon/form/Applications/formperma/CnGE-ltOF9f6AGarv-fLyXrXBPq0bPEOXU57Plb1tfQ',
};

// ── Ensure form_jobcode is present AND path has no double slashes (single, safe redirect) ──
$rawPath = strtok($_SERVER['REQUEST_URI'], '?');

// Collapse repeated slashes (e.g. //jobportal//job-detail.php -> /jobportal/job-detail.php)
$cleanPath = preg_replace('#/{2,}#', '/', $rawPath);

$needsPathFix = ($cleanPath !== $rawPath);
$needsCodeFix = empty($_GET['form_jobcode']) && $jobCodeForForm !== '';

if ($needsPathFix || $needsCodeFix) {
    $query = $_GET;

    if ($needsCodeFix) {
        $query['form_jobcode'] = $jobCodeForForm;
    }

    $redirectUrl = $cleanPath . '?' . http_build_query($query);

    ob_end_clean();
    header('Location: ' . $redirectUrl, true, 301);
    exit;
}

// Increment views
$pdo->prepare("UPDATE jobs SET views = views + 1 WHERE id = ?")->execute([$job['id']]);


// ── SIMILAR JOBS (from v_published_jobs view, same country OR workplace_type OR job_type, excluding current) ──
$similarStmt = $pdo->prepare("
    SELECT id, job_title, slug, client_code, city, state_province, country, workplace_type, job_type, experience, salary_rate, salary_boe
    FROM jobs
    WHERE id != ? && status = 'published'
      AND (
          country = ?
          OR workplace_type = ?
          OR job_type = ?
      )
    ORDER BY published_at DESC
    LIMIT 4
");
$similarStmt->execute([
    $job['id'],
    $job['country'],
    $job['workplace_type'],
    $job['job_type'],
]);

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
        return '<span class="inline-flex h-[15px] w-[22px] items-center justify-center rounded-sm border border-line bg-slate-100 text-[10px] text-ink2">--</span>';
    }

    return '<img class="inline-block rounded-sm border border-line object-cover align-middle" src="' . e($src) . '" width="22" height="15" alt="' . e((string)$country) . ' flag" loading="lazy" style="display:inline-block;width:22px;min-width:22px;height:15px;object-fit:cover;vertical-align:middle">';
}

$sideBar = [
    'Work Experience'   => $job['experience'] ?? '',
    'Salary / Rate'     => $job['salary_rate'] ?? '',
    'Location'          => [
        'text' => $job['workplace_type'] === 'Remote'
            ? ($job['country'] ?? '')
            : trim(implode(', ', array_filter([$job['city'] ?? '', $job['state_province'] ?? '']))),
        'flag' => countryFlag($job['country'] ?? ''),
    ],
    'Job Type'          => $job['job_type'],
    'Timezone'       => $job['timezone'],
    // 'Work Mode'         => $job['workplace_type'],
    // 'Openings'          => '5',
    // 'Visa Sponsorship'  => 'Available',
    // 'Notice Period'     => 'Immediate',
];

$similarJobs = $similarStmt->fetchAll();

// Helper: escape
if (!function_exists('e')) {
    function e($v)
    {
        return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8');
    }
}

// Workplace type → daisyUI semantic badge color
function wpBadgeClass(?string $wp): string
{
    $w = strtolower(trim((string) $wp));
    return match ($w) {
        'remote' => 'badge-info',
        'hybrid' => 'badge-warning',
        'onsite' => 'badge-success',
        default  => 'badge-neutral',
    };
}

// Format date
function fmtDate($d)
{
    if (!$d) return '—';
    return date('M j, Y', strtotime($d));
}

// Close date based on the publish/create timestamp
function jobCloseDateFromCreatedAt($createdAt)
{
    if (!$createdAt) return null;

    try {
        $created = new DateTimeImmutable($createdAt);
        return $created->modify('+28 days');
    } catch (Exception $exception) {
        return null;
    }
}

$jobCloseDate = jobCloseDateFromCreatedAt($job['created_at'] ?? '');
$days = $jobCloseDate ? max(0, (int)(new DateTimeImmutable('today'))->diff($jobCloseDate)->format('%r%a')) : null;
$isJobClosed = strtolower((string)($job['status'] ?? '')) === 'closed' || ($days !== null && $days <= 0);
$requestScheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$requestHost = $_SERVER['HTTP_HOST'] ?? parse_url(SITE_URL, PHP_URL_HOST) ?? 'localhost';
$jobApplyQuery = $_GET;
$jobApplyUrl = $requestScheme . '://' . $requestHost . $cleanPath . '?' . http_build_query($jobApplyQuery);
$jobLocationText = $job['workplace_type'] === 'remote' ? $job['country'] : trim(implode(', ', array_filter([
    $job['city'] ?? '',
    $job['state_province'] ?? '',
    $job['country'] ?? '',
])));
$jobMetaDescription = trim(implode(' | ', array_filter([
    $jobLocationText ? 'Location: ' . $jobLocationText : '',
    !empty($job['job_type']) ? 'Type: ' . $job['job_type'] : '',
    !empty($job['workplace_type']) ? 'Work Mode: ' . $job['workplace_type'] : '',
    !empty($job['experience']) ? 'Experience: ' . $job['experience'] : '',
])));
$jobShareText = implode("\n", array_filter([
    $job['job_title'] ?? '',
    $jobLocationText ? 'Location: ' . $jobLocationText : '',
    !empty($job['job_type']) ? 'Job Type: ' . $job['job_type'] : '',
    !empty($job['workplace_type']) ? 'Work Mode: ' . $job['workplace_type'] : '',
    !empty($job['experience']) ? 'Experience: ' . $job['experience'] : '',
    'Apply here: ' . $jobApplyUrl,
]));
/**
 * Job Detail Page — Multi-Country Recruitment Job Portal
 * Built with PHP + Tailwind CSS + daisyUI
 *
 * All job data below is stored in a single associative array so this
 * page can easily be swapped to pull from a database later.
 */

?>
<!DOCTYPE html>
<html lang="en" data-theme="accelon">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($job['job_title']) ?> — <?= e($job['client_code']) ?></title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Lato:wght@400;700&display=swap" rel="stylesheet">
    <meta name="description" content="<?= e($jobMetaDescription) ?>">
    <link rel="canonical" href="<?= e($jobApplyUrl) ?>">
    <meta property="og:type" content="article">
    <meta property="og:title" content="<?= e($job['job_title'] ?? 'Job Details') ?> | Accelon Careers">
    <meta property="og:description" content="<?= e($jobMetaDescription) ?>">
    <meta property="og:url" content="<?= e($jobApplyUrl) ?>">
    <meta property="og:site_name" content="Accelon Careers">
    <meta name="twitter:card" content="summary">
    <meta name="twitter:title" content="<?= e($job['job_title'] ?? 'Job Details') ?> | Accelon Careers">
    <meta name="twitter:description" content="<?= e($jobMetaDescription) ?>">

    <link href="https://cdn.jsdelivr.net/npm/daisyui@5" rel="stylesheet" type="text/css" />
    <link href="https://cdn.jsdelivr.net/npm/daisyui@5/themes.css" rel="stylesheet" type="text/css" />
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <?php include __DIR__ . "/theme.php"; ?>

    <style>
        .job-detail-page {
            --font-head: 'Lato', sans-serif;
            --font-sans: 'Lato', sans-serif;
            --detail-bg: #f0f2f7;
            --detail-surface: #ffffff;
            --detail-text-primary: #0d1117;
            --detail-text-muted: #4a5568;
            --detail-accent: #1A4C8F;
            --detail-accent-light: #e8eef8;
            --detail-border: #dde3ed;
            --detail-radius-card: 18px;
            --detail-shadow-card: 0 2px 12px rgba(26, 76, 143, .07);
            min-height: 100vh;
            font-family: 'Lato', sans-serif !important;
            background: var(--detail-bg);
            color: var(--detail-text-primary);
        }

        .job-detail-page,
        .job-detail-page :where(*, *::before, *::after, button, input, select, textarea),
        .job-detail-page :where(h1, h2, h3, .font-head) {
            font-family: 'Lato', sans-serif !important;
        }

        .job-detail-nav {
            position: sticky;
            top: 0;
            z-index: 100;
            display: flex;
            align-items: center;
            gap: 10px;
            min-height: 58px;
            padding: 0 32px;
            background: #ffffff;
            border-bottom: 1px solid var(--detail-border);
            box-shadow: 0 1px 6px rgba(0, 0, 0, .06);
        }

        .job-detail-nav-brand {
            display: inline-flex;
            align-items: center;
            flex-shrink: 0;
            text-decoration: none;
        }

        .job-detail-nav-brand img {
            display: block;
            padding: 22px 15px 18px;
            /* width: 126px; */
            max-width: 126px;
            height: auto;
        }

        .job-detail-nav-sep {
            flex-shrink: 0;
            color: var(--detail-border);
            font-size: 18px;
        }

        .job-detail-nav-crumb {
            color: var(--detail-text-muted);
            font-size: 13px;
            text-decoration: none;
            transition: color .15s ease;
        }

        .job-detail-nav-crumb:hover {
            color: var(--detail-accent);
        }

        .job-detail-nav-crumb.active {
            min-width: 0;
            overflow: hidden;
            color: var(--detail-text-primary);
            font-weight: 600;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .job-detail-nav-actions {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-left: auto;
        }

        .job-detail-nav-link {
            color: var(--detail-text-primary);
            font-size: 13px;
            font-weight: 500;
            text-decoration: none;
            white-space: nowrap;
            transition: color .15s ease;
        }

        .job-detail-nav-link:hover {
            color: var(--detail-accent);
        }

        .job-detail-shell {
            max-width: 1080px;
            margin: 0 auto;
            padding: 40px 28px 90px;
        }

        .job-detail-back {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 18px;
            color: var(--detail-text-muted);
            font-size: 13px;
            font-weight: 500;
            text-decoration: none;
            transition: color .15s ease;
        }

        .job-detail-back:hover {
            color: var(--detail-accent);
        }

        .job-header {
            position: relative;
            overflow: hidden;
            margin-bottom: 28px;
            padding: 20px 40px 0px;
            background: #ffffff;
            border: 1px solid var(--detail-border);
            border-radius: var(--detail-radius-card);
            box-shadow: var(--detail-shadow-card);
        }

        .job-header::before {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            left: 0;
            height: 4px;
            background: linear-gradient(90deg, var(--detail-accent) 0%, #3a7bd5 100%);
        }

        .job-dept-label {
            margin-bottom: 10px;
            color: var(--detail-accent);
            font-size: 11px;
            font-weight: 700;
            letter-spacing: .1em;
            text-transform: uppercase;
        }

        .job-header h1 {
            margin: 0 0 6px;
            font-family: 'Lato', sans-serif !important;
            color: var(--detail-text-primary);
            font-size: clamp(22px, 3.2vw, 32px);
            font-weight: 700;
            line-height: 1.18;
            letter-spacing: 0;
        }

        .meta-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-top: 18px;
        }

        .meta-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 13px;
            color: #ffffff;
            background: #245699;
            border: 1px solid #245699;
            border-radius: 8px;
            font-size: 12.5px;
            font-weight: 500;
            line-height: 1.35;
            white-space: nowrap;
        }

        .meta-chip svg {
            width: 13px;
            height: 13px;
            flex-shrink: 0;
        }

        /* .job-header-divider {
            height: 1px;
            margin: 22px 0 18px;
            background: var(--detail-border);
        } */

        /* .job-header-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 24px;
        } */

        /* .job-header-action {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 0;
            color: var(--detail-text-muted);
            background: transparent;
            border: 0;
            font-size: 13px;
            font-weight: 500;
            cursor: pointer;
            transition: color .15s ease;
        }

        .job-header-action:hover {
            color: var(--detail-accent);
        } */

        /* .job-action-status {
            min-height: 1.25rem;
            margin-top: 10px;
            color: #15803d;
            font-size: 13px;
            font-weight: 500;
        } */

        .rich-content,
        .rich-content :where(*) {
            font-family: 'Lato', sans-serif !important;
        }

        .rich-content :where(p) {
            margin-bottom: 1rem;
        }

        .rich-content :where(p:last-child) {
            margin-bottom: 0;
        }

        .rich-content :where(ul) {
            list-style: disc;
            padding-left: 1.25rem;
            margin: .3rem 0 1.1rem;
        }

        .rich-content :where(ol) {
            list-style: decimal;
            padding-left: 1.25rem;
            margin: .3rem 0 1.1rem;
        }

        .rich-content :where(ul, ol) :where(ul, ol) {
            margin: .3rem 0 .3rem;
        }

        .rich-content :where(li) {
            display: list-item;
            margin-bottom: .5rem;
            line-height: 1.7;
            padding-left: .15rem;
        }

        .rich-content :where(li)::marker {
            color: var(--color-primary);
        }

        .rich-content :where(strong) {
            font-weight: 700;
            color: var(--color-ink);
        }

        .rich-content :where(a) {
            color: var(--color-primary) !important;
            font-weight: 600;
            text-decoration: underline;
            text-underline-offset: 3px;
        }

        .rich-content :where(a:hover) {
            color: #123765 !important;
        }

        .rich-content li[class*="MsoList"] {
            list-style: disc;
            text-indent: 0 !important;
            padding-left: 0;
        }

        .rich-content span[style*="font-family: Symbol"],
        .rich-content span[style*="mso-"] {
            display: none;
        }

        .zoho-apply-form {
            width: 100%;
            max-height: min(78vh, 760px);
            overflow: auto;
            border: 1px solid var(--color-base-300);
            border-radius: 12px;
            background: var(--detail-surface);
        }

        .zoho-apply-form iframe {
            display: block;
            width: 100% !important;
            min-height: min(78vh, 760px);
            border: 0;
        }

        .apply-modal-box {
            width: min(980px, calc(100vw - 2rem));
            max-width: min(980px, calc(100vw - 2rem));
            max-height: calc(100vh - 2rem);
            padding: 0;
            overflow: hidden;
            border-radius: 18px;
        }

        @media (max-width: 760px) {
            .job-detail-nav {
                gap: 8px;
                padding: 0 16px;
            }

            .job-detail-nav-brand img {
                width: 104px;
            }

            .job-detail-nav-actions {
                display: none;
            }

            .job-detail-shell {
                padding: 26px 16px 70px;
            }

            .job-header {
                padding: 28px 20px 24px;
            }

            .meta-chip {
                max-width: 100%;
                white-space: normal;
            }
        }
    </style>
</head>

<body class="job-detail-page bg-bg text-ink">

    <!-- Top Navbar -->
    <nav class="job-detail-nav bg-surface print:hidden">
        <a href="https://accelonconsulting.com" class="job-detail-nav-brand" aria-label="Accelon Consulting">
            <img src="https://www.accelonconsulting.com/wp-content/uploads/2025/07/Accelon-logo.webp" alt="Accelon Consulting">
        </a>
        <span class="job-detail-nav-sep">/</span>
        <a href="https://www.accelonconsulting.com/careers/" class="job-detail-nav-crumb">All Jobs</a>
        <span class="job-detail-nav-sep">/</span>
        <span class="job-detail-nav-crumb active"><?= e($job['job_title']) ?></span>
        <div class="job-detail-nav-actions">
            <a href="https://www.accelonconsulting.com/careers/" class="job-detail-nav-link">&larr; View all jobs</a>
        </div>
    </nav>

    <div class="job-detail-shell">
        <?php if ($isJobClosed): ?>
            <div class="mx-auto grid min-h-[52vh] max-w-3xl place-items-center px-4 py-16 md:px-8">
                <div class="card w-full border border-line bg-surface shadow-sm">
                    <div class="card-body items-center gap-5 p-8 text-center md:p-10">
                        <div class="grid size-14 place-items-center rounded-full bg-primary/10 text-primary">
                            <svg class="size-7" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                <path d="M12 8v4l2.5 2.5M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" />
                            </svg>
                        </div>
                        <h1 class="text-2xl font-bold text-ink md:text-3xl">This job is closed</h1>
                        <p class="max-w-2xl text-base leading-7 text-ink2 md:text-lg">
                            The job link you have is now closed for new submissions. You can explore our Career Page for currently active opportunities.
                        </p>
                        <div class="card-actions justify-center pt-2">
                            <a class="btn btn-primary rounded-xl px-6 !text-white" href="https://www.accelonconsulting.com/careers/">
                                View Career Page
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        <?php else: ?>

            <!-- Header Card -->
            <div class="max-w-6xl mx-auto px-4 md:px-8 py-6">

                <!-- Header Card -->
                <div class="card bg-surface border-t-4 border-primary rounded-2xl shadow-sm mb-8">
                    <div class="card-body">
                        <p class="text-primary text-xs font-bold tracking-wider uppercase ">
                            <!-- <?php echo htmlspecialchars($job['type']); ?> -->
                            <?= e($job['job_type'] ?: '') ?>
                        </p>
                        <h1 class="text-3xl font-extrabold text-ink mb-2">
                            <!-- <?php echo htmlspecialchars($job['title']); ?> -->
                            <?= e($job['job_title']) ?>
                        </h1>

                        <div class="flex flex-wrap gap-2 ">
                            <span class="badge badge-lg bg-primary text-white text-sm border-none font-medium gap-1 py-3">
                                <svg class="w-3.5 h-3.5 shrink-0" viewBox="0 0 20 20" fill="none" xmlns="http://www.w3.org/2000/svg">
                                    <circle cx="10" cy="10" r="8" stroke="currentColor" stroke-width="1.5" />
                                    <path d="M2 10h16M10 2c-2 2-3 5-3 8s1 6 3 8M10 2c2 2 3 5 3 8s-1 6-3 8" stroke="currentColor" stroke-width="1.3" stroke-linecap="round" />
                                </svg>
                                <!-- <?php echo $job['country_flag']; ?> -->
                                <?= strtolower(trim((string) ($job['workplace_type'] ?? ''))) === 'remote'
                                    ? e($job['country'] ?? '')
                                    : e(implode(', ', array_filter([
                                        $job['city'] ?? '',
                                        $job['state_province'] ?? '',
                                        $job['country'] ?? '',
                                    ]))) ?>
                            </span>
                            <span class="badge badge-lg bg-primary text-white text-sm border-none font-medium gap-1 py-3">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M17.657 16.657L13.414 20.9a2 2 0 01-2.828 0l-4.243-4.243a8 8 0 1111.314 0z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                                <?= e($job['workplace_type']) ?>
                            </span>
                            <span class="badge badge-lg bg-primary text-white text-sm border-none font-medium gap-1">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M20 7h-3V5a2 2 0 00-2-2H9a2 2 0 00-2 2v2H4a1 1 0 00-1 1v10a2 2 0 002 2h14a2 2 0 002-2V8a1 1 0 00-1-1zM9 5h6v2H9V5z" />
                                </svg>
                                Job Code: <?= e($job['client_code']) ?>
                            </span>
                            <?php if ($isJobClosed): ?>
                                <span class="badge badge-lg badge-error badge-soft text-sm font-medium gap-1 py-3">
                                    Job Closed
                                </span>
                            <?php endif; ?>
                        </div>

                        <div class="divider my-0"></div>

                        <div class="flex gap-6 print:hidden">
                            <button type="button" id="shareJobBtn" class="flex items-center gap-2 text-ink2 hover:text-primary text-sm">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.684 13.342a4 4 0 100-2.684m0 2.684a4 4 0 000 -2.684m0 2.684l6.632 3.316m-6.632-6l6.632-3.316m0 0a4 4 0 108-1.658 4 4 0 00-8 1.658zm0 12.632a4 4 0 108-1.658 4 4 0 00-8 1.658z" />
                                </svg>
                                <span>Share</span>
                            </button>
                            <button type="button" id="copyJobLinkBtn" class="flex items-center gap-2 text-ink2 hover:text-primary text-sm">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 5.25h6m-7.5 3h9m-10.5 12h12A1.5 1.5 0 0019.5 19V7.5A1.5 1.5 0 0018 6h-1.5A2.25 2.25 0 0014.25 3.75h-4.5A2.25 2.25 0 007.5 6H6A1.5 1.5 0 004.5 7.5V19A1.5 1.5 0 006 20.5z" />
                                </svg>
                                <span>Copy Link</span>
                            </button>
                            <button type="button" id="printJobBtn" class="flex items-center gap-2 text-ink2 hover:text-primary text-sm">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.72 13.829c-.24.03-.48.062-.72.096m.72-.096a42.415 42.415 0 0110.56 0m-10.56 0L6.34 18m10.94-4.171c.24.03.48.062.72.096m-.72-.096L17.66 18m0 0l.229 2.523a1.125 1.125 0 01-1.12 1.227H7.231c-.662 0-1.18-.568-1.12-1.227L6.34 18m11.318 0h1.091A2.25 2.25 0 0021 15.75V9.456c0-1.081-.768-2.017-1.837-2.185a48.055 48.055 0 00-1.913-.247M6.34 18H5.25A2.25 2.25 0 013 15.75V9.456c0-1.081.768-2.017 1.837-2.185a48.055 48.055 0 011.913-.247m10.5 0a48.536 48.536 0 00-10.5 0m10.5 0V3.375c0-.621-.504-1.125-1.125-1.125h-8.25c-.621 0-1.125.504-1.125 1.125v3.659M18 10.5h.008v.008H18V10.5zm-3 0h.008v.008H15V10.5z" />
                                </svg>
                                <span>Print</span>
                            </button>
                        </div>
                        <p id="jobActionStatus" class=" text-sm text-success print:hidden" role="status" aria-live="polite"></p>
                    </div>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">

                    <!-- Left Column -->
                    <div class="lg:col-span-2 space-y-6">

                        <!-- Job Description -->
                        <?php if ($job['job_description']): ?>
                            <div class="card bg-surface border border-line rounded-2xl">
                                <div class="card-body p-6">
                                    <h2 class="text-primary text-sm font-bold tracking-wider uppercase mb-2">Job Description</h2>
                                    <div class="divider my-0"></div>
                                    <div class="rich-content text-[14.5px] leading-[1.78] text-ink pt-3">
                                        <?= $job['job_description'] ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Key Skills -->
                        <?php if ($job['key_skills']): ?>
                            <div class="card bg-surface border border-line rounded-2xl">
                                <div class="card-body p-6">
                                    <h2 class="text-primary text-sm font-bold tracking-wider uppercase mb-2">Requirements</h2>
                                    <div class="divider my-0"></div>
                                    <div class="rich-content text-[14.5px] leading-[1.78] text-ink pt-3">
                                        <?= $job['key_skills'] ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <!-- Why Join Us -->
                        <?php if ($job['our_terms']): ?>
                            <div class="card bg-surface border border-line rounded-2xl">
                                <div class="card-body p-6">
                                    <h2 class="text-primary text-sm font-bold tracking-wider uppercase mb-2">Why Join Us</h2>
                                    <div class="divider my-0"></div>
                                    <div class="rich-content text-[14.5px] leading-[1.78] text-ink">
                                        <?= $job['our_terms'] ?>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>

                    </div>

                    <!-- Right Sidebar -->
                    <div class="lg:col-span-1">
                        <div class="sticky top-25 space-y-4 w-full">

                            <div class="flex flex-col items-center gap-2">
                                <?php if ($isJobClosed): ?>
                                    <div class="alert alert-error alert-soft w-full rounded-xl text-center">
                                        <span class="w-full text-center font-semibold">This job is closed.</span>
                                    </div>
                                <?php else: ?>
                                    <button type="button" class="btn btn-primary h-14 w-full rounded-xl text-base font-large" style="font-size: 18px" onclick="document.getElementById('applyJobModal').showModal(); initZohoApplyForm();">
                                        Apply Now
                                    </button>
                                <?php endif; ?>
                                <?php if ($isJobClosed): ?>
                                    <p class="text-center text-sm font-medium text-ink2">
                                        The job link you have is now closed for new submissions. You can explore our Career Page for currently active opportunities.
                                    </p>
                                <?php elseif ($days !== null && $jobCloseDate): ?>
                                    <p class="text-center text-sm font-medium text-ink2">
                                        Closes <?= e($jobCloseDate->format('M j, Y')) ?>
                                        <?php if ($days <= 5): ?>
                                            - <strong><?= $days ?> day<?= $days != 1 ? 's' : '' ?> left!</strong>
                                        <?php else: ?>
                                            &nbsp;(<?= $days ?> days left)
                                        <?php endif; ?>
                                    </p>
                                <?php endif; ?>
                            </div>
                            <div class="card bg-surface border border-line rounded-2xl w-full">
                                <div class="card-body divide-y divide-line">
                                    <?php
                                    $first = true;
                                    foreach ($sideBar as $label => $value):
                                    ?>
                                        <div class="<?php echo $first ? 'pb-4' : 'py-1'; ?>">
                                            <p class="text-sm font-semibold text-ink "><?php echo htmlspecialchars($label); ?></p>
                                            <?php if (is_array($value)): ?>
                                                <p class="text-sm text-ink2 flex items-center gap-2">
                                                    <?php echo htmlspecialchars($value['text']); ?>
                                                    <?php if (!empty($value['flag'])) echo $value['flag']; ?>
                                                </p>
                                            <?php else: ?>
                                                <p class="text-sm text-ink2"><?php echo htmlspecialchars($value); ?></p>
                                            <?php endif; ?>
                                        </div>
                                    <?php
                                        $first = false;
                                    endforeach;
                                    ?>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>

            <dialog id="applyJobModal" class="modal modal-middle">
                <div class="modal-box apply-modal-box">
                    <div class="flex items-center justify-between border-b border-base-300 px-5 py-4">
                        <div>
                            <h3 class="text-lg font-bold text-ink">Apply Now</h3>
                            <p class="text-sm text-ink2"><?= e($job['job_title']) ?></p>
                        </div>
                        <form method="dialog">
                            <button class="btn btn-circle btn-ghost btn-sm" aria-label="Close application form">&times;</button>
                        </form>
                    </div>
                    <div class="zoho-apply-form">
                        <div id="zf_div_CnGE-ltOF9f6AGarv-fLyXrXBPq0bPEOXU57Plb1tfQ"></div>
                    </div>
                </div>
                <form method="dialog" class="modal-backdrop">
                    <button>close</button>
                </form>
            </dialog>

            <script>
                const shareJobButton = document.getElementById('shareJobBtn');
                const copyJobLinkButton = document.getElementById('copyJobLinkBtn');
                const printJobButton = document.getElementById('printJobBtn');
                const jobActionStatus = document.getElementById('jobActionStatus');
                const jobApplyUrl = <?= json_encode($jobApplyUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
                const applyingJobCode = <?= json_encode($jobCodeForForm, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
                const applyingLocation = <?= json_encode($applyCountryFormValue, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
                const zohoApplyFormBaseUrl = <?= json_encode($applyFormBaseUrl, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
                const zohoApplyFormId = 'zf_div_CnGE-ltOF9f6AGarv-fLyXrXBPq0bPEOXU57Plb1tfQ';
                let zohoApplyFormLoaded = false;

                function buildZohoApplyFormUrl() {
                    const formUrl = new URL(zohoApplyFormBaseUrl);
                    formUrl.searchParams.set('zf_rszfm', '1');

                    if (applyingJobCode) {
                        formUrl.searchParams.set('SingleLine1', applyingJobCode);
                        formUrl.searchParams.set('form_jobcode', applyingJobCode);
                        formUrl.searchParams.set('job_code', applyingJobCode);
                        formUrl.searchParams.set('Applying_for_Job_Code', applyingJobCode);
                    }

                    if (applyingLocation) {
                        formUrl.searchParams.set('Address_Country', applyingLocation);
                        formUrl.searchParams.set('Location', applyingLocation);
                        formUrl.searchParams.set('location', applyingLocation);
                        formUrl.searchParams.set('country', applyingLocation);
                        formUrl.searchParams.set('Applying_for_Location', applyingLocation);
                    }

                    let ifrmSrc = formUrl.toString();

                    try {
                        if (typeof ZFAdvLead !== 'undefined' && typeof zfutm_zfAdvLead !== 'undefined') {
                            for (let prmIdx = 0; prmIdx < ZFAdvLead.utmPNameArr.length; prmIdx++) {
                                let utmPm = ZFAdvLead.utmPNameArr[prmIdx];
                                utmPm = (ZFAdvLead.isSameDomian && (ZFAdvLead.utmcustPNameArr.indexOf(utmPm) === -1)) ? 'zf_' + utmPm : utmPm;
                                const utmVal = zfutm_zfAdvLead.zfautm_gC_enc(ZFAdvLead.utmPNameArr[prmIdx]);
                                if (typeof utmVal !== 'undefined' && utmVal !== '') {
                                    ifrmSrc += (ifrmSrc.indexOf('?') > 0 ? '&' : '?') + utmPm + '=' + utmVal;
                                }
                            }
                        }

                        if (typeof ZFLead !== 'undefined' && typeof zfutm_zfLead !== 'undefined') {
                            for (let prmIdx = 0; prmIdx < ZFLead.utmPNameArr.length; prmIdx++) {
                                const utmPm = ZFLead.utmPNameArr[prmIdx];
                                const utmVal = zfutm_zfLead.zfutm_gC_enc(ZFLead.utmPNameArr[prmIdx]);
                                if (typeof utmVal !== 'undefined' && utmVal !== '') {
                                    ifrmSrc += (ifrmSrc.indexOf('?') > 0 ? '&' : '?') + utmPm + '=' + utmVal;
                                }
                            }
                        }

                        if (!((new RegExp('[?&]referrername=')).test(ifrmSrc))) {
                            let rfr = window.location.href;

                            try {
                                rfr = window.self !== window.top ?
                                    window.top.location.href :
                                    (/^https?:\/\/[\w.-]+\.[a-zA-Z]{2,}/i.test(rfr) ? rfr : '');
                            } catch (e) {}

                            if (rfr && rfr !== '') {
                                if (rfr.length > 1800) {
                                    const queryIndex = rfr.indexOf('?');
                                    if (queryIndex > -1) {
                                        rfr = rfr.substring(0, queryIndex);
                                    }
                                    if (rfr.length > 1800) {
                                        rfr = rfr.substring(0, 1800);
                                    }
                                }
                                ifrmSrc += (ifrmSrc.indexOf('?') > 0 ? '&' : '?') + 'referrername=' + encodeURIComponent(rfr);
                            }
                        }
                    } catch (e) {}

                    return ifrmSrc;
                }

                function initZohoApplyForm() {
                    const formTarget = document.getElementById(zohoApplyFormId);
                    if (!formTarget || zohoApplyFormLoaded || formTarget.getElementsByTagName('iframe').length) {
                        return;
                    }

                    const frame = document.createElement('iframe');
                    frame.src = buildZohoApplyFormUrl();
                    frame.style.border = 'none';
                    frame.style.height = '2022px';
                    frame.style.width = '100%';
                    frame.style.transition = 'all 0.5s ease';
                    frame.setAttribute('aria-label', 'ROW - Applications');
                    formTarget.appendChild(frame);
                    zohoApplyFormLoaded = true;
                }

                window.addEventListener('message', function(event) {
                    const evntData = event.data;
                    if (!evntData || evntData.constructor !== String) {
                        return;
                    }

                    const zf_ifrm_data = evntData.split('|');
                    if (zf_ifrm_data.length !== 2 && zf_ifrm_data.length !== 3) {
                        return;
                    }

                    const zf_perma = zf_ifrm_data[0];
                    const parsedHeight = parseInt(zf_ifrm_data[1], 10);
                    if (Number.isNaN(parsedHeight)) {
                        return;
                    }

                    const zf_ifrm_ht_nw = (parsedHeight + 15) + 'px';
                    const formTarget = document.getElementById(zohoApplyFormId);
                    const iframe = formTarget?.getElementsByTagName('iframe')[0];

                    if (!iframe || iframe.src.indexOf('formperma') <= 0 || iframe.src.indexOf(zf_perma) <= 0) {
                        return;
                    }

                    if (iframe.style.height !== zf_ifrm_ht_nw) {
                        iframe.style.height = zf_ifrm_ht_nw;
                    }
                }, false);

                function setJobActionStatus(message) {
                    if (!jobActionStatus) return;
                    jobActionStatus.textContent = message;
                    window.clearTimeout(setJobActionStatus.timer);
                    setJobActionStatus.timer = window.setTimeout(() => {
                        jobActionStatus.textContent = '';
                    }, 2500);
                }

                shareJobButton?.addEventListener('click', () => {
                    const linkedInShareUrl = new URL('https://www.linkedin.com/feed/');
                    linkedInShareUrl.searchParams.set('shareActive', 'true');
                    linkedInShareUrl.searchParams.set('text', <?= json_encode($jobShareText, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>);

                    const shareWindow = window.open(linkedInShareUrl.toString(), '_blank', 'noopener,noreferrer');
                    if (!shareWindow) {
                        setJobActionStatus('Please allow pop-ups to share this job on LinkedIn.');
                    }
                });

                copyJobLinkButton?.addEventListener('click', async () => {
                    try {
                        if (navigator.clipboard && window.isSecureContext) {
                            await navigator.clipboard.writeText(jobApplyUrl);
                        } else {
                            const tempInput = document.createElement('textarea');
                            tempInput.value = jobApplyUrl;
                            tempInput.setAttribute('readonly', '');
                            tempInput.style.position = 'fixed';
                            tempInput.style.opacity = '0';
                            document.body.appendChild(tempInput);
                            tempInput.select();
                            document.execCommand('copy');
                            tempInput.remove();
                        }
                        setJobActionStatus('Job link copied.');
                    } catch (error) {
                        setJobActionStatus('Could not copy the link. Please try again.');
                    }
                });

                printJobButton?.addEventListener('click', () => {
                    window.print();
                });
            </script>
        <?php endif; ?>
    </div>
</body>

</html>