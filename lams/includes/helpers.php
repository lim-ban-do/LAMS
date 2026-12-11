<?php
declare(strict_types=1);

/**
 * Shared escaping, formatting, flash messaging, and pagination utilities.
 */

function e($value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function setFlash(string $type, string $message): void
{
    $allowed = ['success', 'danger', 'warning', 'info'];
    $_SESSION['_lams_flash'] = [
        'type'    => in_array($type, $allowed, true) ? $type : 'info',
        'message' => $message,
    ];
}

/**
 * @return array{type:string,message:string}|null
 */
function pullFlash(): ?array
{
    if (empty($_SESSION['_lams_flash']) || !is_array($_SESSION['_lams_flash'])) {
        return null;
    }
    $flash = $_SESSION['_lams_flash'];
    unset($_SESSION['_lams_flash']);
    return [
        'type'    => (string) ($flash['type'] ?? 'info'),
        'message' => (string) ($flash['message'] ?? ''),
    ];
}

function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

function formatDateTime(?string $dt, string $format = 'd M Y, H:i'): string
{
    if ($dt === null || trim($dt) === '') {
        return '—';
    }
    $ts = strtotime($dt);
    return $ts !== false ? date($format, $ts) : $dt;
}

function formatTime(?string $dt): string
{
    return formatDateTime($dt, 'H:i:s');
}

function formatDuration(?int $minutes): string
{
    if ($minutes === null || $minutes < 0) {
        return '0m';
    }
    if ($minutes < 60) {
        return $minutes . 'm';
    }
    $hours = intdiv($minutes, 60);
    $rem = $minutes % 60;
    return $rem > 0 ? "{$hours}h {$rem}m" : "{$hours}h";
}

function nameInitials(string $fullName): string
{
    $parts = preg_split('/\s+/', trim($fullName)) ?: [];
    $initials = '';
    foreach ($parts as $p) {
        if ($p !== '') {
            $initials .= strtoupper(substr($p, 0, 1));
        }
        if (strlen($initials) >= 2) {
            break;
        }
    }
    return $initials !== '' ? $initials : 'ST';
}

function studentStatusClass(string $status): string
{
    switch ($status) {
        case 'Active':
            return 'status-text-success';
        case 'Suspended':
            return 'status-text-danger';
        default:
            return 'status-text-warning';
    }
}

function decisionClass(string $decision): string
{
    return $decision === 'GRANTED' ? 'status-text-success' : 'status-text-danger';
}

function neutralizeSpreadsheetCell(string $value): string
{
    if ($value === '') {
        return '';
    }
    $first = $value[0];
    if (in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

function sanitizeDownloadName(string $name, string $fallback = 'lams_report'): string
{
    $clean = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($name)) ?? '';
    return $clean !== '' ? $clean : $fallback;
}

function buildQuery(array $overrides = []): string
{
    $merged = array_merge($_GET, $overrides);
    $filtered = [];
    foreach ($merged as $k => $v) {
        if ($v !== null && $v !== '') {
            $filtered[$k] = $v;
        }
    }
    return http_build_query($filtered);
}

function renderPagination(int $total, int $perPage, int $currentPage): string
{
    $totalPages = (int) ceil($total / max(1, $perPage));
    if ($totalPages <= 1) {
        return '';
    }

    $html = '<nav aria-label="Table pagination" class="d-flex align-items-center justify-content-between pt-3 border-top border-subtle mt-2">';
    $start = (($currentPage - 1) * $perPage) + 1;
    $end = min($total, $currentPage * $perPage);
    $html .= '<span class="text-muted small tabular-nums">Showing ' . $start . '–' . $end . ' of ' . $total . '</span>';
    $html .= '<div class="d-flex align-items-center gap-1">';

    if ($currentPage > 1) {
        $html .= '<a class="btn btn-sm btn-outline-secondary" href="?' . e(buildQuery(['page' => $currentPage - 1])) . '">Previous</a>';
    } else {
        $html .= '<button type="button" class="btn btn-sm btn-outline-secondary" disabled>Previous</button>';
    }

    $windowStart = max(1, $currentPage - 2);
    $windowEnd = min($totalPages, $currentPage + 2);
    for ($p = $windowStart; $p <= $windowEnd; $p++) {
        $activeClass = $p === $currentPage ? 'btn-primary' : 'btn-outline-secondary';
        $html .= '<a class="btn btn-sm ' . $activeClass . ' tabular-nums" href="?' . e(buildQuery(['page' => $p])) . '">' . $p . '</a>';
    }

    if ($currentPage < $totalPages) {
        $html .= '<a class="btn btn-sm btn-outline-secondary" href="?' . e(buildQuery(['page' => $currentPage + 1])) . '">Next</a>';
    } else {
        $html .= '<button type="button" class="btn btn-sm btn-outline-secondary" disabled>Next</button>';
    }

    $html .= '</div></nav>';
    return $html;
}
