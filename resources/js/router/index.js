import { createRouter, createWebHistory } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import HomeView from '@/views/HomeView.vue';
import LoginView from '@/views/auth/LoginView.vue';
import RegisterView from '@/views/auth/RegisterView.vue';
import DashboardView from '@/views/client/DashboardView.vue';
import AiChatView from '@/views/client/AiChatView.vue';

const routes = [
    {
        path: '/',
        name: 'home',
        component: HomeView,
    },
    {
        path: '/login',
        name: 'login',
        component: LoginView,
        meta: { guestOnly: true },
    },
    {
        path: '/register',
        name: 'register',
        component: RegisterView,
        meta: { guestOnly: true },
    },
    {
        path: '/forgot-password',
        name: 'forgot-password',
        component: () => import('@/views/auth/ForgotPasswordView.vue'),
        meta: { guestOnly: true },
    },
    {
        path: '/reset-password',
        name: 'reset-password',
        component: () => import('@/views/auth/ResetPasswordView.vue'),
    },
    {
        path: '/notifications',
        name: 'notifications',
        component: () => import('@/views/client/NotificationsView.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/profile',
        name: 'profile',
        component: () => import('@/views/client/ProfileView.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/check-email',
        name: 'check-email',
        component: () => import('@/views/auth/CheckEmailView.vue'),
    },
    {
        path: '/auth/verified',
        name: 'auth.verified',
        component: () => import('@/views/auth/EmailVerifiedView.vue'),
    },
    {
        path: '/auth/google/callback',
        name: 'auth.google.callback',
        component: () => import('@/views/auth/GoogleCallbackView.vue'),
    },
    // ── Client Routes ──
    {
        path: '/kritik-saran',
        name: 'feedback',
        component: () => import('@/views/FeedbackView.vue'),
    },
    {
        path: '/client',
        name: 'client.dashboard',
        component: DashboardView,
        meta: { requiresAuth: true, roles: ['client', 'corporate'] },
    },
    {
        path: '/client/membership',
        name: 'client.membership',
        component: () => import('@/views/client/MembershipView.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/client/wallet',
        name: 'client.wallet',
        component: () => import('@/views/client/WalletView.vue'),
        meta: { requiresAuth: true, roles: ['client', 'corporate'] },
    },
    {
        path: '/client/consultations',
        name: 'client.consultations',
        component: () => import('@/views/client/ConsultationsView.vue'),
        meta: { requiresAuth: true, roles: ['client', 'corporate'] },
    },
    {
        path: '/client/consultations/:publicRef',
        name: 'client.consultations.detail',
        component: () => import('@/views/client/ConsultationDetailView.vue'),
        meta: { requiresAuth: true, roles: ['client', 'corporate'] },
    },
    {
        path: '/client/notifications',
        name: 'client.notifications',
        component: () => import('@/views/client/NotificationsView.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/client/profile',
        name: 'client.profile',
        component: () => import('@/views/client/ProfileView.vue'),
        meta: { requiresAuth: true },
    },
    {
        path: '/client/ai-chat',
        name: 'client.ai-chat',
        component: AiChatView,
    },
    {
        path: '/client/cases',
        name: 'client.cases',
        component: () => import('@/views/client/CasesView.vue'),
        meta: { requiresAuth: true, roles: ['client', 'corporate'] },
    },
    {
        path: '/client/cases/new',
        redirect: '/client/cases/create',
    },
    {
        path: '/client/cases/create',
        name: 'client.cases.create',
        component: () => import('@/views/client/CreateCaseView.vue'),
        meta: { requiresAuth: true, roles: ['client', 'corporate'] },
    },
    {
        path: '/client/cases/:id',
        name: 'client.cases.detail',
        component: () => import('@/views/client/CaseDetailView.vue'),
        meta: { requiresAuth: true, roles: ['client', 'corporate'] },
    },
    {
        path: '/client/cases/:id/chat',
        name: 'client.cases.chat',
        component: () => import('@/views/client/CaseChatView.vue'),
        meta: { requiresAuth: true, roles: ['client', 'corporate'] },
    },
    // ── Paralegal Routes ──
    {
        path: '/paralegal',
        name: 'paralegal.dashboard',
        component: () => import('@/views/paralegal/DashboardView.vue'),
        meta: { requiresAuth: true, roles: ['paralegal'] },
    },
    {
        path: '/paralegal/kanban',
        redirect: '/paralegal',
    },
    {
        path: '/paralegal/verification',
        name: 'paralegal.verification',
        component: () => import('@/views/paralegal/VerificationView.vue'),
        meta: { requiresAuth: true, roles: ['paralegal'] },
    },
    {
        path: '/paralegal/marketplace',
        name: 'paralegal.marketplace',
        component: () => import('@/views/paralegal/MarketplaceView.vue'),
        meta: { requiresAuth: true, roles: ['paralegal'] },
    },
    {
        path: '/paralegal/consultations',
        name: 'paralegal.consultations',
        component: () => import('@/views/paralegal/ConsultationsView.vue'),
        meta: { requiresAuth: true, roles: ['paralegal'] },
    },
    {
        path: '/paralegal/consultations/:publicRef',
        name: 'paralegal.consultations.detail',
        component: () => import('@/views/paralegal/ConsultationDetailView.vue'),
        meta: { requiresAuth: true, roles: ['paralegal'] },
    },
    {
        path: '/paralegal/cases/:id',
        name: 'paralegal.cases.detail',
        component: () => import('@/views/paralegal/CaseDetailView.vue'),
        meta: { requiresAuth: true, roles: ['paralegal'] },
    },
    {
        path: '/paralegal/wallet',
        name: 'paralegal.wallet',
        component: () => import('@/views/paralegal/WalletView.vue'),
        meta: { requiresAuth: true, roles: ['paralegal'] },
    },
    // ── Lawyer Routes ──
    {
        path: '/lawyer',
        name: 'lawyer.dashboard',
        component: () => import('@/views/lawyer/DashboardView.vue'),
        meta: { requiresAuth: true, roles: ['lawyer'] },
    },
    {
        path: '/lawyer/verification',
        name: 'lawyer.verification',
        component: () => import('@/views/lawyer/VerificationView.vue'),
        meta: { requiresAuth: true, roles: ['lawyer'] },
    },
    {
        path: '/lawyer/cases',
        name: 'lawyer.cases',
        component: () => import('@/views/lawyer/CasesView.vue'),
        meta: { requiresAuth: true, roles: ['lawyer'] },
    },
    {
        path: '/lawyer/cases/:id',
        name: 'lawyer.cases.detail',
        component: () => import('@/views/paralegal/CaseDetailView.vue'),
        meta: { requiresAuth: true, roles: ['lawyer'] },
    },
    {
        path: '/lawyer/revenue',
        name: 'lawyer.revenue',
        component: () => import('@/views/lawyer/RevenueView.vue'),
        meta: { requiresAuth: true, roles: ['lawyer'] },
    },
    {
        path: '/lawyer/wallet',
        name: 'lawyer.wallet',
        component: () => import('@/views/lawyer/WalletView.vue'),
        meta: { requiresAuth: true, roles: ['lawyer'] },
    },
    {
        // Catch-all route to home
        path: '/:pathMatch(.*)*',
        redirect: '/',
    },
];

const router = createRouter({
    history: createWebHistory(),
    routes,
    scrollBehavior(to, from, savedPosition) {
        if (savedPosition) {
            return savedPosition;
        }
        if (to.hash) {
            return { el: to.hash, behavior: 'smooth' };
        }
        return { top: 0 };
    },
});

router.beforeEach(async (to, from, next) => {
    const auth = useAuthStore();
    const token = localStorage.getItem('rci_token');
    let user = null;
    try {
        user = JSON.parse(localStorage.getItem('rci_user') || 'null');
    } catch {
        user = null;
    }

    const dashboardFor = (role) => (role === 'paralegal' ? 'paralegal.dashboard' : role === 'lawyer' ? 'lawyer.dashboard' : 'client.dashboard');

    // ── Redirect verified users AWAY from check-email page ──
    if (to.name === 'check-email' && token && user) {
        // Selalu cek ulang ke server, karena localStorage bisa basi
        await auth.fetchUser();
        if (!localStorage.getItem('rci_token')) {
            next({ name: 'login' });
            return;
        }
        // Re-read user setelah fetchUser memperbarui localStorage
        const freshUser = auth.user;
        if (freshUser?.is_verified === true) {
            next({ name: dashboardFor(freshUser.role) });
            return;
        }
    }

    // ── Unverified jangan masuk dashboard ──
    const needsVerified = ['client.dashboard', 'paralegal.dashboard', 'lawyer.dashboard'].includes(to.name);
    if (needsVerified && token && user && user.is_verified === false) {
        // Data di localStorage bisa basi (mis. email diverifikasi di tab/browser/perangkat lain).
        // Cek ulang ke server sebelum memutuskan.
        await auth.fetchUser();
        if (!localStorage.getItem('rci_token')) {
            next({ name: 'login', query: { redirect: to.fullPath } });
            return;
        }
        // Re-read dari store (fetchUser sudah update auth.user & localStorage)
        const freshUser = auth.user;
        if (freshUser?.is_verified === false) {
            next({ name: 'check-email', query: { email: freshUser.email } });
            return;
        }
    }

    if (to.meta.requiresAuth && !token) {
        next({ name: 'login', query: { redirect: to.fullPath } });
    } else if (to.meta.guestOnly && token) {
        next({ name: dashboardFor(user?.role) });
    } else if (to.meta.roles && token && user?.role && !to.meta.roles.includes(user.role)) {
        const target = dashboardFor(user.role);
        if (to.name !== target) {
            next({ name: target });
        } else {
            next();
        }
    } else {
        next();
    }
});

export default router;
