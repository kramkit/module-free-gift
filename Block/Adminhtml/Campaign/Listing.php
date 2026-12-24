<?php

declare(strict_types=1);

namespace KramKit\FreeGift\Block\Adminhtml\Campaign;

use KramKit\FreeGift\Model\CampaignRepository;
use Magento\Backend\Block\Template;
use Magento\Framework\Phrase;

class Listing extends Template
{
    private const PAGE_SIZE = 25;

    public function __construct(
        Template\Context $context,
        private readonly CampaignRepository $campaigns,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /** @return array<string, Phrase> */
    public function statuses(): array
    {
        return [
            'active' => __('Active'),
            'scheduled' => __('Scheduled'),
            'disabled' => __('Disabled'),
            'ended' => __('Ended')
        ];
    }

    /** @return array{search: string, status: string} */
    public function filters(): array
    {
        $search = $this->getRequest()->getParam('search', '');
        $status = $this->getRequest()->getParam('status', '');

        return [
            'search' => is_string($search) ? mb_substr(trim($search), 0, 120) : '',
            'status' => is_string($status) && isset($this->statuses()[$status]) ? $status : ''
        ];
    }

    public function workspace(): array
    {
        $campaigns = $this->campaigns->all();
        $metrics = $this->campaigns->metrics();
        $filters = $this->filters();
        $rows = [];
        $active = 0;
        $now = gmdate('Y-m-d H:i:s');

        foreach ($campaigns as $campaign) {
            $campaign['status'] = $this->status($campaign, $now);
            $active += (int)($campaign['status'] === 'active');
            if ($filters['status'] !== '' && $campaign['status'] !== $filters['status']) {
                continue;
            }

            $haystack = implode(' ', [
                $campaign['name'],
                $campaign['title'],
                implode(' ', $campaign['gift_skus']),
                implode(' ', $campaign['include_skus'])
            ]);
            if ($filters['search'] === '' || mb_stripos($haystack, $filters['search']) !== false) {
                $rows[] = $campaign;
            }
        }

        $count = count($rows);
        $pages = max(1, (int)ceil($count / self::PAGE_SIZE));
        $page = max(1, min($pages, (int)$this->getRequest()->getParam('page', 1)));
        $pageRows = array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        $experiments = $this->experiments($campaigns, $pageRows);

        return [
            'total' => count($campaigns),
            'active' => $active,
            'units' => array_sum(array_column($metrics, 'units')),
            'orders' => array_sum(array_column($metrics, 'orders')),
            'count' => $count,
            'pages' => $pages,
            'page' => $page,
            'rows' => $pageRows,
            'experiments' => $experiments,
            'metrics' => $metrics
        ];
    }

    private function experiments(array $campaigns, array $pageRows): array
    {
        $visible = array_fill_keys(array_column($pageRows, 'experiment'), true);
        $experiments = [];
        foreach ($campaigns as $campaign) {
            $name = $campaign['experiment'] ?? '';
            $variant = $campaign['variant'] ?? '';
            if ($name !== '' && isset($visible[$name]) && in_array($variant, ['A', 'B'], true)) {
                $experiments[$name][$variant] = $campaign;
            }
        }

        return $experiments;
    }

    public function currency(array $campaign, array $stats): string
    {
        $currency = $stats['currency'] ?? '';
        if ($currency === '') {
            $currency = $campaign['budget_currency'] ?? '';
        }

        return preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : '';
    }

    public function amount(mixed $amount, string $currency): string
    {
        return $currency === '' || !is_numeric($amount)
            ? '—'
            : sprintf('%s %s', $currency, number_format((float)$amount, 2));
    }

    public function conversion(array $stats): Phrase|string
    {
        $offered = (int)($stats['offered'] ?? 0);
        if ($offered < 1) {
            return '—';
        }

        return __('%1%', number_format((int)($stats['converted'] ?? 0) * 100 / $offered, 1));
    }

    private function status(array $campaign, string $now): string
    {
        if (!$campaign['enabled']) {
            return 'disabled';
        }
        if ($campaign['ends_at'] && $campaign['ends_at'] < $now) {
            return 'ended';
        }
        if ($campaign['starts_at'] && $campaign['starts_at'] > $now) {
            return 'scheduled';
        }

        return 'active';
    }

    public function schedule(array $campaign): Phrase
    {
        $start = $campaign['starts_at'];
        $end = $campaign['ends_at'];
        if ($start && $end) {
            return __('%1 to %2', $start, $end);
        }
        if ($start) {
            return __('From %1', $start);
        }
        if ($end) {
            return __('Until %1', $end);
        }

        return __('No schedule');
    }

    public function pageUrl(int $page): string
    {
        $query = $this->filters();
        $query['page'] = $page;
        return $this->getUrl('kramkitgiftadmin/campaign/index', ['_query' => $query]);
    }
}
