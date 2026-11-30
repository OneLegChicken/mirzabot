import { j as ui, o as useLocation, r as React, u as useNavigate } from './vendor-CIGJ9g2q.js';
import { P as PageTransition } from './page-transition-BW0vKBw7.js';
import { B as Button } from './button-DVA8JUsJ.js';
import { I as Input } from './input-BR9BBPrf.js';
import { a as api } from './index-C-2a0Dur.js';
import { C as Card, a as CardContent } from './card-nJeJbIly.js';

const filters = {
    all: 'همه',
    active: 'فعال',
    renewal: 'نیاز به تمدید',
    archived: 'بایگانی',
};

const statuses = {
    active: ['bg-green-500', 'فعال'],
    expired: ['bg-yellow-500', 'پایان زمان'],
    limited: ['bg-red-500', 'پایان حجم'],
    on_hold: ['bg-purple-500', 'در انتظار'],
    disabled: ['bg-gray-500', 'غیرفعال'],
};

function ServiceRow({ service, onOpen, onRestore, restoring }) {
    const [color, status] = statuses[service.status] ?? ['bg-gray-500', 'نامشخص'];

    return ui.jsx(Card, {
        children: ui.jsxs(CardContent, {
            className: 'p-3 flex items-center justify-between gap-3',
            children: [
                ui.jsxs('div', {
                    className: 'flex items-center gap-2 min-w-0',
                    children: [
                        ui.jsx('span', { className: 'h-2 w-2 rounded-full shrink-0 ' + color, role: 'img', 'aria-label': status, title: status }),
                        ui.jsx('div', {
                            className: 'font-semibold min-w-0 break-all',
                            children: ui.jsx('bdi', { children: service.username }),
                        }),
                    ],
                }),
                ui.jsx(Button, {
                    variant: 'secondary',
                    size: 'sm',
                    disabled: service.archived && restoring,
                    onClick: service.archived ? onRestore : onOpen,
                    children: service.archived ? 'بازگردانی' : 'جزئیات',
                }),
            ],
        }),
    });
}

export default function Services() {
    const navigate = useNavigate();
    const { search } = useLocation();
    const params = new URLSearchParams(search);
    const requestedFilter = params.get('filter');
    const filter = Object.hasOwn(filters, requestedFilter) ? requestedFilter : 'all';
    const requestedPage = Number(params.get('page'));
    const page = Number.isSafeInteger(requestedPage) && requestedPage > 0 ? requestedPage : 1;
    const query = params.get('q') ?? '';
    const [input, setInput] = React.useState(query);
    const [result, setResult] = React.useState(null);
    const [loadError, setLoadError] = React.useState('');
    const [actionMessage, setActionMessage] = React.useState('');
    const [restoring, setRestoring] = React.useState(false);
    const [revision, setRevision] = React.useState(0);

    const viewPath = React.useCallback((nextFilter, nextPage, nextQuery) => {
        const next = new URLSearchParams();
        if (nextFilter !== 'all') next.set('filter', nextFilter);
        if (nextPage > 1) next.set('page', nextPage);
        if (nextQuery) next.set('q', nextQuery);
        return '/services' + (next.size ? '?' + next.toString() : '');
    }, []);

    React.useEffect(() => {
        setInput(query);
    }, [query]);
    React.useEffect(() => {
        const nextQuery = input.trim();
        if (nextQuery === query) return;
        const timeout = setTimeout(() => navigate(viewPath(filter, 1, nextQuery), { replace: true }), 350);
        return () => clearTimeout(timeout);
    }, [input, query, filter, navigate, viewPath]);

    React.useEffect(() => {
        const controller = new AbortController();
        setResult(null);
        setLoadError('');
        api.get('/miniapp', {
            params: { actions: 'invoices', filter, page, q: query, limit: 10 },
            signal: controller.signal,
        }).then(({ data }) => {
            if (controller.signal.aborted) return;
            if (!data.status) {
                setLoadError('خطا در دریافت سرویس‌ها');
                return;
            }
            if (data.meta.currentPage !== page) {
                navigate(viewPath(filter, data.meta.currentPage, query), { replace: true });
                return;
            }
            setResult(data);
        }).catch(() => {
            if (!controller.signal.aborted) setLoadError('خطا در ارتباط با سرور');
        });
        return () => controller.abort();
    }, [filter, page, query, revision, navigate, viewPath]);

    async function restoreService(id) {
        setRestoring(true);
        setActionMessage('');
        try {
            const { data } = await api.post('/miniapp', { actions: 'restore_service', invoice_id: id });
            setActionMessage(data.msg);
            if (data.status) setRevision(value => value + 1);
        } catch {
            setActionMessage('بازگردانی انجام نشد. دوباره تلاش کنید.');
        } finally {
            setRestoring(false);
        }
    }

    return ui.jsx(PageTransition, {
        children: ui.jsxs('div', {
            className: 'container mx-auto px-4 py-8 mb-16 font-vazir max-w-md',
            dir: 'rtl',
            children: [
                ui.jsx('h1', { className: 'text-2xl font-bold mb-4', children: 'سرویس‌ها' }),
                ui.jsx('div', {
                    className: 'grid grid-cols-2 gap-2 mb-4',
                    children: Object.entries(filters).map(([value, label]) => ui.jsx(Button, {
                        variant: value === filter ? 'default' : 'outline',
                        'aria-pressed': value === filter,
                        onClick: () => {
                            setActionMessage('');
                            navigate(viewPath(value, 1, input.trim()));
                        },
                        children: label,
                    }, value)),
                }),
                ui.jsx(Input, {
                    type: 'search',
                    className: 'mb-4',
                    'aria-label': 'جستجوی سرویس‌ها',
                    placeholder: 'جستجوی سرویس‌ها',
                    value: input,
                    onChange: event => setInput(event.target.value),
                }),
                actionMessage && ui.jsx('p', { role: 'status', className: 'mb-4', children: actionMessage }),
                loadError && ui.jsxs('div', {
                    className: 'space-y-2',
                    children: [
                        ui.jsx('p', { role: 'alert', children: loadError }),
                        ui.jsx(Button, { variant: 'outline', onClick: () => setRevision(value => value + 1), children: 'تلاش دوباره' }),
                    ],
                }),
                !result && !loadError && ui.jsx('p', { role: 'status', children: 'در حال بارگذاری سرویس‌ها…' }),
                result?.obj.length === 0 && ui.jsx('p', { children: 'هیچ سرویسی یافت نشد.' }),
                result && ui.jsx('div', {
                    className: 'space-y-2',
                    children: result.obj.map(service => ui.jsx(ServiceRow, {
                        service,
                        restoring,
                        onOpen: () => navigate('/services/' + encodeURIComponent(service.username) + search),
                        onRestore: () => restoreService(service.id),
                    }, service.id)),
                }),
                result && result.meta.totalPages > 1 && ui.jsxs('div', {
                    className: 'flex justify-between mt-4',
                    children: [
                        ui.jsx(Button, { variant: 'outline', disabled: page <= 1, onClick: () => navigate(viewPath(filter, page - 1, query)), children: 'قبلی' }),
                        ui.jsx(Button, { variant: 'outline', disabled: page >= result.meta.totalPages, onClick: () => navigate(viewPath(filter, page + 1, query)), children: 'بعدی' }),
                    ],
                }),
            ],
        }),
    });
}