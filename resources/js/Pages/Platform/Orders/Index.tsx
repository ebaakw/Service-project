import PlatformAdminLayout from '@/Layouts/PlatformAdminLayout';
import DataTable from '@/Components/ui/DataTable';
import Pagination from '@/Components/ui/Pagination';
import StatusBadge from '@/Components/ui/StatusBadge';
import TableCard from '@/Components/ui/TableCard';
import type { TableToolbarColumn } from '@/Components/ui/TableToolbar';
import TableToolbar from '@/Components/ui/TableToolbar';
import type { PageProps } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useMemo, useState } from 'react';

type Row = {
    id: number;
    order_number: string;
    status: string;
    total_amount: string | number | null;
    created_at: string | null;
    last_message_at?: string | null;
    last_message_preview?: string | null;
    company: { name: string; name_ar?: string | null; name_en?: string | null } | null;
    customer: { user: { name: string; name_ar?: string | null; name_en?: string | null; email?: string | null; phone?: string | null } } | null;
};

type Paginated<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    current_page?: number;
    last_page?: number;
    prev_page_url?: string | null;
    next_page_url?: string | null;
    from?: number | null;
    to?: number | null;
    total?: number | null;
};

type Filters = {
    search: string;
    status: string;
    confirmation?: string;
    date_from: string;
    date_to: string;
    has_messages?: boolean;
    per_page?: number;
};

type ConfirmationSummary = {
    awaiting_confirmation: number;
    escalated: number;
    platform_escalated: number;
};

function localizedName(
    locale: string,
    row: { name: string; name_ar?: string | null; name_en?: string | null } | null | undefined,
): string {
    if (!row) {
        return '—';
    }
    if (locale === 'en') {
        return row.name_en || row.name_ar || row.name;
    }
    return row.name_ar || row.name_en || row.name;
}

function formatDateTime(value: string | null, locale: string): string {
    if (!value) {
        return '—';
    }

    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return new Intl.DateTimeFormat(locale === 'ar' ? 'ar' : 'en', {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(date);
}

function orderStatusVariant(status: string) {
    if (status === 'completed') return 'success' as const;
    if (status === 'cancelled' || status === 'expired') return 'danger' as const;
    if (status === 'pending_payment' || status === 'searching_technician' || status === 'waiting_customer_payment') return 'warning' as const;
    if (status === 'assigned' || status === 'accepted') return 'primary' as const;
    if (status === 'technician_on_way' || status === 'arrived' || status === 'started') return 'info' as const;
    return 'secondary' as const;
}

export default function PlatformOrdersIndex({
    orders,
    filters,
    confirmationSummary,
}: {
    orders: Paginated<Row>;
    filters: Filters;
    confirmationSummary?: ConfirmationSummary;
}) {
    const page = usePage<PageProps>().props;
    const t = page.t?.orders ?? {};
    const actions = page.t?.actions ?? {};
    const locale = page.locale;
    const isRtl = page.direction === 'rtl';
    const statusLabels = page.enumLabels?.order_status ?? {};
    const [search, setSearch] = useState(filters.search ?? '');
    const [confirmation, setConfirmation] = useState(filters.confirmation ?? '');
    const [status, setStatus] = useState(filters.status ?? '');
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? '');
    const [dateTo, setDateTo] = useState(filters.date_to ?? '');
    const [hasMessages, setHasMessages] = useState(Boolean(filters.has_messages));
    const [perPage, setPerPage] = useState<number>(Number(filters.per_page ?? 10) || 10);
    const [isFiltering, setIsFiltering] = useState(false);
    const [visibleColumnIds, setVisibleColumnIds] = useState<string[]>([]);
    const hasActiveFilters = Boolean(
        (filters.search ?? '').trim()
            || (filters.status ?? '').trim()
            || (filters.confirmation ?? '').trim()
            || (filters.date_from ?? '').trim()
            || (filters.date_to ?? '').trim()
            || filters.has_messages,
    );

    const applyFilters = (nextPerPage = perPage, nextConfirmation = confirmation) => {
        setIsFiltering(true);
        router.get(
            route('platform.orders.index'),
            {
                search: search || undefined,
                status: status || undefined,
                confirmation: nextConfirmation || undefined,
                date_from: dateFrom || undefined,
                date_to: dateTo || undefined,
                has_messages: hasMessages ? 1 : undefined,
                per_page: nextPerPage || undefined,
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onFinish: () => setIsFiltering(false),
            },
        );
    };

    const resetFilters = () => {
        setSearch('');
        setStatus('');
        setConfirmation('');
        setDateFrom('');
        setDateTo('');
        setHasMessages(false);
        setPerPage(10);
        setIsFiltering(true);
        router.get(
            route('platform.orders.index'),
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onFinish: () => setIsFiltering(false),
            },
        );
    };

    const tableColumns: Array<
        TableToolbarColumn<Row> & {
            key: string;
            header: ReactNode;
            className?: string;
            headerClassName?: string;
        }
    > = useMemo(
        () => [
            {
                id: 'order',
                key: 'order',
                label: t.col_order ?? 'Order',
                header: t.col_order ?? 'Order',
                render: (o) => <span dir="ltr">{o.order_number}</span>,
                searchText: (o) => o.order_number ?? '',
            },
            {
                id: 'company',
                key: 'company',
                label: t.col_company ?? 'Company',
                header: t.col_company ?? 'Company',
                render: (o) => localizedName(locale, o.company),
                searchText: (o) => localizedName(locale, o.company),
            },
            {
                id: 'customer',
                key: 'customer',
                label: t.col_customer ?? 'Customer',
                header: t.col_customer ?? 'Customer',
                render: (o) => localizedName(locale, o.customer?.user ?? null),
                searchText: (o) => {
                    const user = o.customer?.user;
                    return `${localizedName(locale, user ?? null)} ${user?.email ?? ''} ${user?.phone ?? ''}`.trim();
                },
            },
            {
                id: 'collected_amount',
                key: 'collected_amount',
                label: t.col_collected_amount ?? 'Collected amount',
                header: t.col_collected_amount ?? 'Collected amount',
                render: (o) => (
                    <span dir="ltr">{o.total_amount != null && o.total_amount !== '' ? String(o.total_amount) : '—'}</span>
                ),
                searchText: (o) => String(o.total_amount ?? ''),
            },
            {
                id: 'created_at',
                key: 'created_at',
                label: t.col_created_at ?? 'Created at',
                header: t.col_created_at ?? 'Created at',
                render: (o) => <span dir="ltr">{formatDateTime(o.created_at, locale)}</span>,
                searchText: (o) => o.created_at ?? '',
            },
            {
                id: 'status',
                key: 'status',
                label: t.col_status ?? 'Status',
                header: t.col_status ?? 'Status',
                render: (o) => (
                    <StatusBadge variant={orderStatusVariant(o.status)} pill>
                        {statusLabels[o.status] ?? o.status}
                    </StatusBadge>
                ),
                searchText: (o) => `${statusLabels[o.status] ?? ''} ${o.status}`.trim(),
            },
            {
                id: 'last_message',
                key: 'last_message',
                label: t.col_last_message ?? 'Last message',
                header: t.col_last_message ?? 'Last message',
                render: (o) =>
                    o.last_message_at ? (
                        <div>
                            <div className="small text-truncate" style={{ maxWidth: 220 }}>
                                {o.last_message_preview || '—'}
                            </div>
                            <div className="text-muted" style={{ fontSize: 11 }} dir="ltr">
                                {formatDateTime(o.last_message_at, locale)}
                            </div>
                        </div>
                    ) : (
                        '—'
                    ),
                searchText: (o) => `${o.last_message_preview ?? ''} ${o.last_message_at ?? ''}`.trim(),
            },
            {
                id: 'actions',
                key: 'actions',
                label: t.col_actions ?? 'Actions',
                header: <span className="d-block text-end">{t.col_actions ?? 'Actions'}</span>,
                className: 'text-end',
                render: (o) => (
                    <div className="btn-group">
                        <Link href={route('platform.orders.show', o.id)} className="btn btn-outline-primary btn-sm">
                            {t.view ?? 'View'}
                        </Link>
                    </div>
                ),
            },
        ],
        [locale, statusLabels, t],
    );

    const resolvedVisibleColumnIds = visibleColumnIds.length > 0 ? visibleColumnIds : tableColumns.map((c) => c.id);
    const visibleTableColumns = tableColumns.filter((c) => resolvedVisibleColumnIds.includes(c.id));

    return (
        <PlatformAdminLayout
            header={
                <h4 className="m-0 font-weight-bold text-dark">
                    {t.page_title ?? 'Orders'}
                </h4>
            }
        >
            <Head title={t.page_title ?? 'Orders'} />

            <div className="row mb-3">
                <div className="col-md-4 mb-2">
                    <button
                        type="button"
                        className={`btn btn-block ${confirmation === 'awaiting_confirmation' ? 'btn-primary' : 'btn-outline-primary'}`}
                        onClick={() => {
                            const next = confirmation === 'awaiting_confirmation' ? '' : 'awaiting_confirmation';
                            setConfirmation(next);
                            applyFilters(perPage, next);
                        }}
                    >
                        {t.summary_awaiting ?? 'Awaiting confirmation'}
                        <span className="badge badge-light mx-2" dir="ltr">
                            {confirmationSummary?.awaiting_confirmation ?? 0}
                        </span>
                    </button>
                </div>
                <div className="col-md-4 mb-2">
                    <button
                        type="button"
                        className={`btn btn-block ${confirmation === 'escalated' ? 'btn-warning' : 'btn-outline-warning'}`}
                        onClick={() => {
                            const next = confirmation === 'escalated' ? '' : 'escalated';
                            setConfirmation(next);
                            applyFilters(perPage, next);
                        }}
                    >
                        {t.summary_escalated ?? 'Referred to company'}
                        <span className="badge badge-light mx-2" dir="ltr">
                            {confirmationSummary?.escalated ?? 0}
                        </span>
                    </button>
                </div>
                <div className="col-md-4 mb-2">
                    <button
                        type="button"
                        className={`btn btn-block ${confirmation === 'platform_escalated' ? 'btn-danger' : 'btn-outline-danger'}`}
                        onClick={() => {
                            const next = confirmation === 'platform_escalated' ? '' : 'platform_escalated';
                            setConfirmation(next);
                            applyFilters(perPage, next);
                        }}
                    >
                        {t.summary_platform_escalated ?? 'Escalated to platform'}
                        <span className="badge badge-light mx-2" dir="ltr">
                            {confirmationSummary?.platform_escalated ?? 0}
                        </span>
                    </button>
                </div>
            </div>

            <div className={hasActiveFilters ? 'card card-outline card-primary' : 'card card-outline card-primary collapsed-card'}>
                <div className="card-header" data-card-widget="collapse" style={{ cursor: 'pointer' }}>
                    <h3 className="card-title">
                        <span>
                            <i className="fas fa-filter" />
                        </span>
                        <span className="mx-1">{actions.filter ?? 'Filter'}</span>
                    </h3>
                    <div className="card-tools">
                        <button type="button" className="btn btn-tool">
                            <i className="fas fa-plus" />
                        </button>
                    </div>
                </div>
                <div className="card-body" style={hasActiveFilters ? undefined : ({ display: 'none' } as any)}>
                    <form
                        className="row"
                        onSubmit={(e) => {
                            e.preventDefault();
                            applyFilters();
                        }}
                    >
                        <div className="col-sm-12 col-md-4 mb-3">
                            <label className="small text-muted">{actions.search ?? 'Search'}</label>
                            <input
                                className="form-control"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder={t.search_placeholder ?? 'Search by order, company, or customer...'}
                                style={{ textAlign: isRtl ? 'right' : 'left' }}
                            />
                        </div>

                        <div className="col-sm-12 col-md-3 mb-3">
                            <label className="small text-muted">{t.col_status ?? 'Status'}</label>
                            <select className="custom-select" value={status} onChange={(e) => setStatus(e.target.value)}>
                                <option value="">{t.status_all ?? 'All statuses'}</option>
                                {Object.entries(statusLabels).map(([value, label]) => (
                                    <option key={value} value={value}>
                                        {label}
                                    </option>
                                ))}
                            </select>
                        </div>

                        <div className="col-sm-12 col-md-2 mb-3">
                            <label className="small text-muted">{t.date_from ?? 'From date'}</label>
                            <input
                                type="date"
                                className="form-control"
                                value={dateFrom}
                                onChange={(e) => setDateFrom(e.target.value)}
                                style={{ textAlign: isRtl ? 'right' : 'left' }}
                            />
                        </div>

                        <div className="col-sm-12 col-md-2 mb-3">
                            <label className="small text-muted">{t.date_to ?? 'To date'}</label>
                            <input
                                type="date"
                                className="form-control"
                                value={dateTo}
                                onChange={(e) => setDateTo(e.target.value)}
                                style={{ textAlign: isRtl ? 'right' : 'left' }}
                            />
                        </div>

                        <div className="col-sm-12 col-md-3 mb-3 d-flex align-items-end">
                            <div className="custom-control custom-checkbox mb-2">
                                <input
                                    type="checkbox"
                                    className="custom-control-input"
                                    id="platform-orders-has-messages"
                                    checked={hasMessages}
                                    onChange={(e) => setHasMessages(e.target.checked)}
                                />
                                <label className="custom-control-label" htmlFor="platform-orders-has-messages">
                                    {t.has_messages ?? 'Has chat'}
                                </label>
                            </div>
                        </div>

                        <div className="col-sm-12" style={{ textAlign: isRtl ? 'right' : 'left' }}>
                            <button type="submit" className="btn btn-primary px-4" disabled={isFiltering}>
                                <i className={isRtl ? 'fas fa-filter ms-1' : 'fas fa-filter me-1'} />
                                {actions.filter ?? 'Filter'}
                            </button>
                            <button
                                type="button"
                                className="btn btn-danger px-4 mx-2"
                                onClick={resetFilters}
                                disabled={isFiltering}
                            >
                                <i className={isRtl ? 'fas fa-undo ms-1' : 'fas fa-undo me-1'} />
                                {actions.reset ?? 'Reset'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <TableCard title={t.list_title ?? 'Orders list'} bodyPadding={false}>
                <div className="p-3 border-bottom">
                    <TableToolbar<Row>
                        rows={orders.data}
                        columns={tableColumns}
                        showSearch={false}
                        exportFilename="platform-orders"
                        persistKey="platform.orders.index"
                        onVisibleColumnIdsChange={(ids) => setVisibleColumnIds(ids)}
                        showPerPage
                        perPage={perPage}
                        perPageOptions={[10, 25, 50, 100]}
                        onPerPageChange={(value) => {
                            const next = Number(value) || 10;
                            setPerPage(next);
                            applyFilters(next);
                        }}
                    />
                </div>

                <DataTable<Row>
                    columns={visibleTableColumns}
                    rows={orders.data}
                    rowKey={(o) => o.id}
                    emptyTitle={t.empty ?? 'No orders found.'}
                />

                <div className="px-3 pb-3">
                    <Pagination
                        links={orders.links}
                        data={{
                            current_page: orders.current_page,
                            last_page: orders.last_page,
                            prev_page_url: orders.prev_page_url,
                            next_page_url: orders.next_page_url,
                            from: orders.from,
                            to: orders.to,
                            total: orders.total,
                        }}
                    />
                </div>
            </TableCard>
        </PlatformAdminLayout>
    );
}
