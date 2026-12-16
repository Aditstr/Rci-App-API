<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { Menu, X, LogOut, LayoutDashboard, MessageSquare, Sparkles, Crown, Wallet, Bell, User, Briefcase, Scale, TrendingUp } from 'lucide-vue-next';

const router = useRouter();
const route = useRoute();
const auth = useAuthStore();
const mobileOpen = ref(false);
const avatarBroken = ref(false);
const unreadCount = ref(0);
let unreadTimer = null;

watch(() => auth.user?.avatar_url, () => {
    avatarBroken.value = false;
});

const fetchUnreadCount = async () => {
    if (!auth.isAuthenticated) {
        unreadCount.value = 0;
        return;
    }
    try {
        const res = await api.get('/notifications/unread-count');
        unreadCount.value = Number(res.data?.data?.unread_count ?? 0);
    } catch {
        // Silent: navbar badge is non-critical.
    }
};

const unreadBadge = computed(() => (unreadCount.value > 99 ? '99+' : String(unreadCount.value)));

watch(() => auth.isAuthenticated, (authed) => {
    if (authed) fetchUnreadCount();
    else unreadCount.value = 0;
});

watch(() => route.fullPath, () => {
    if (auth.isAuthenticated) fetchUnreadCount();
});

const onNotificationsUpdated = () => fetchUnreadCount();

onMounted(() => {
    fetchUnreadCount();
    window.addEventListener('rci:notifications-updated', onNotificationsUpdated);
    unreadTimer = setInterval(() => {
        if (document.visibilityState === 'visible' && auth.isAuthenticated) {
            fetchUnreadCount();
        }
    }, 30000);
});

onBeforeUnmount(() => {
    window.removeEventListener('rci:notifications-updated', onNotificationsUpdated);
    if (unreadTimer) clearInterval(unreadTimer);
});

const dashboardPath = computed(() => {
    if (auth.role === 'paralegal') return '/paralegal';
    if (auth.role === 'lawyer') return '/lawyer';
    return '/client';
});

const handleLogout = async () => {
    await auth.logout();
    router.push('/login');
};
</script>

<template>
    <nav class="sticky top-0 z-50 w-full border-b border-slate-200/80 bg-white/85 backdrop-blur-md transition-all">
        <div class="max-w-7xl mx-auto flex items-center justify-between px-6 sm:px-8 py-3.5">
            <router-link to="/" class="flex items-center gap-2.5 text-inherit no-underline group">
                <img
                    src="/images/rci-logo.jpg"
                    alt="RCI"
                    class="w-9 h-9 rounded-lg object-contain bg-white p-0.5 shadow-sm group-hover:scale-105 transition-transform"
                />
                <span class="font-extrabold text-xl tracking-tight text-slate-900">
                    RCI<span class="text-[#fc5000]">.</span>
                </span>
            </router-link>

            <!-- Desktop Links -->
            <div class="hidden lg:flex items-center gap-6 text-sm font-medium text-slate-600">
                <router-link to="/" class="hover:text-slate-900 transition-colors">
                    Beranda
                </router-link>
                <router-link to="/client/ai-chat" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5 font-semibold text-slate-800">
                    <Sparkles class="w-4 h-4 text-[#fc5000]" />
                    Konsultasi AI
                </router-link>
                <router-link v-if="auth.isAuthenticated && auth.role === 'lawyer'" to="/lawyer/cases" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <Scale class="w-4 h-4 text-[#fc5000]" />
                    Kasus
                </router-link>
                <router-link v-if="auth.isAuthenticated && auth.role === 'lawyer'" to="/lawyer/revenue" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <TrendingUp class="w-4 h-4 text-[#fc5000]" />
                    Pendapatan
                </router-link>
                <router-link v-if="auth.isAuthenticated && auth.role === 'lawyer'" to="/lawyer/wallet" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <Wallet class="w-4 h-4 text-[#fc5000]" />
                    Dompet
                </router-link>
                <router-link v-if="auth.isAuthenticated && auth.role === 'paralegal'" to="/paralegal/consultations" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <MessageSquare class="w-4 h-4 text-[#fc5000]" />
                    Antrean Konsultasi
                </router-link>
                <router-link v-if="auth.isAuthenticated && auth.role === 'paralegal'" to="/paralegal/marketplace" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <Briefcase class="w-4 h-4 text-[#fc5000]" />
                    Marketplace
                </router-link>
                <router-link v-if="auth.isAuthenticated && auth.role === 'paralegal'" to="/paralegal/wallet" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <Wallet class="w-4 h-4 text-[#fc5000]" />
                    Dompet
                </router-link>
                <router-link v-if="auth.isAuthenticated && auth.role === 'client'" to="/client/consultations" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <MessageSquare class="w-4 h-4 text-[#fc5000]" />
                    Konsultasi
                </router-link>
                <router-link v-if="auth.isAuthenticated" to="/client/membership" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <Crown class="w-4 h-4 text-[#fc5000]" />
                    Membership
                </router-link>
                <router-link v-if="auth.isAuthenticated && auth.role === 'client'" to="/client/wallet" class="hover:text-[#fc5000] transition-colors flex items-center gap-1.5">
                    <Wallet class="w-4 h-4 text-[#fc5000]" />
                    Dompet
                </router-link>
                <router-link v-if="!auth.isAuthenticated" to="/#layanan" class="hover:text-slate-900 transition-colors">
                    Layanan
                </router-link>
                <router-link v-if="!auth.isAuthenticated" to="/#cara-kerja" class="hover:text-slate-900 transition-colors">
                    Cara Kerja
                </router-link>
            </div>

            <!-- Actions -->
            <div class="hidden lg:flex items-center gap-3">
                <template v-if="auth.isAuthenticated">
                    <router-link :to="dashboardPath">
                        <Button variant="outline" size="sm" class="gap-2 rounded-full border-slate-200 hover:bg-slate-50 text-slate-700">
                            <LayoutDashboard class="w-4 h-4" />
                            Dashboard
                        </Button>
                    </router-link>
                    <router-link to="/notifications" aria-label="Notifikasi" class="relative">
                        <Button variant="ghost" size="icon" title="Notifikasi" class="text-slate-600 hover:text-[#fc5000]">
                            <Bell class="w-4 h-4" />
                        </Button>
                        <span
                            v-if="unreadCount > 0"
                            class="pointer-events-none absolute -top-0.5 -right-0.5 min-w-[18px] h-[18px] px-1 rounded-full bg-[#fc5000] text-white text-[10px] font-bold leading-none flex items-center justify-center ring-2 ring-white"
                        >
                            {{ unreadBadge }}
                        </span>
                    </router-link>
                    <router-link to="/profile" class="flex items-center gap-2.5 pl-2 border-l border-slate-200 hover:opacity-80 transition-opacity">
                        <img
                            v-if="auth.user?.avatar_url && !avatarBroken"
                            :src="auth.user.avatar_url"
                            :alt="auth.userName"
                            class="h-8 w-8 rounded-full object-cover ring-2 ring-[#fc5000]/20"
                            @error="avatarBroken = true"
                        />
                        <Avatar v-else class="h-8 w-8 ring-2 ring-[#fc5000]/20">
                            <AvatarFallback class="bg-[#fc5000] text-white font-semibold text-xs">
                                {{ auth.userName.charAt(0).toUpperCase() }}
                            </AvatarFallback>
                        </Avatar>
                        <span class="text-sm font-medium max-w-[130px] truncate text-slate-800">
                            {{ auth.userName }}
                        </span>
                    </router-link>
                    <Button variant="ghost" size="icon" @click="handleLogout" title="Keluar" class="text-slate-400 hover:text-red-600">
                        <LogOut class="w-4 h-4" />
                    </Button>
                </template>
                <template v-else>
                    <router-link to="/login">
                        <Button variant="ghost" size="sm" class="font-medium text-slate-700 hover:text-slate-900">
                            Masuk
                        </Button>
                    </router-link>
                    <router-link to="/register">
                        <Button size="sm" class="bg-[#fc5000] hover:bg-[#e04700] text-white rounded-full font-medium px-5 shadow-sm">
                            Mulai Gratis
                        </Button>
                    </router-link>
                </template>
            </div>

            <!-- Mobile toggle -->
            <button
                type="button"
                class="lg:hidden p-2 text-slate-700 hover:text-slate-900"
                @click="mobileOpen = !mobileOpen"
                aria-label="Toggle navigation"
            >
                <Menu v-if="!mobileOpen" class="w-6 h-6" />
                <X v-else class="w-6 h-6" />
            </button>
        </div>

        <!-- Mobile Drawer -->
        <div
            v-if="mobileOpen"
            class="lg:hidden border-t border-slate-200 bg-white px-6 py-4 flex flex-col gap-3 shadow-lg"
        >
            <router-link
                to="/"
                class="py-2 text-sm font-medium text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                Beranda
            </router-link>
            <router-link
                to="/client/ai-chat"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <Sparkles class="w-4 h-4 text-[#fc5000]" />
                Konsultasi AI
            </router-link>
            <router-link
                v-if="auth.isAuthenticated && auth.role === 'lawyer'"
                to="/lawyer/cases"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <Scale class="w-4 h-4 text-[#fc5000]" />
                Kasus Advokat
            </router-link>
            <router-link
                v-if="auth.isAuthenticated && auth.role === 'lawyer'"
                to="/lawyer/revenue"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <TrendingUp class="w-4 h-4 text-[#fc5000]" />
                Pendapatan
            </router-link>
            <router-link
                v-if="auth.isAuthenticated && auth.role === 'lawyer'"
                to="/lawyer/wallet"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <Wallet class="w-4 h-4 text-[#fc5000]" />
                Dompet Advokat
            </router-link>
            <router-link
                v-if="auth.isAuthenticated && auth.role === 'paralegal'"
                to="/paralegal/consultations"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <MessageSquare class="w-4 h-4 text-[#fc5000]" />
                Antrean Konsultasi
            </router-link>
            <router-link
                v-if="auth.isAuthenticated && auth.role === 'paralegal'"
                to="/paralegal/marketplace"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <Briefcase class="w-4 h-4 text-[#fc5000]" />
                Job Marketplace
            </router-link>
            <router-link
                v-if="auth.isAuthenticated && auth.role === 'paralegal'"
                to="/paralegal/wallet"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <Wallet class="w-4 h-4 text-[#fc5000]" />
                Dompet Paralegal
            </router-link>
            <router-link
                v-if="auth.isAuthenticated && auth.role === 'client'"
                to="/client/consultations"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <MessageSquare class="w-4 h-4 text-[#fc5000]" />
                Konsultasi Paralegal
            </router-link>
            <router-link
                v-if="auth.isAuthenticated"
                to="/client/membership"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <Crown class="w-4 h-4 text-[#fc5000]" />
                Membership
            </router-link>
            <router-link
                v-if="auth.isAuthenticated && auth.role === 'client'"
                to="/client/wallet"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <Wallet class="w-4 h-4 text-[#fc5000]" />
                Dompet &amp; Top-up
            </router-link>
            <router-link
                v-if="auth.isAuthenticated"
                to="/notifications"
                class="py-2 text-sm font-medium flex items-center justify-between gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <span class="flex items-center gap-2">
                    <Bell class="w-4 h-4 text-[#fc5000]" />
                    Notifikasi
                </span>
                <span
                    v-if="unreadCount > 0"
                    class="min-w-[20px] h-5 px-1.5 rounded-full bg-[#fc5000] text-white text-[11px] font-bold flex items-center justify-center"
                >
                    {{ unreadBadge }}
                </span>
            </router-link>
            <router-link
                v-if="auth.isAuthenticated"
                to="/profile"
                class="py-2 text-sm font-medium flex items-center gap-2 text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                <User class="w-4 h-4 text-[#fc5000]" />
                Profil Saya
            </router-link>
            <router-link
                v-if="!auth.isAuthenticated"
                to="/#layanan"
                class="py-2 text-sm font-medium text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                Layanan
            </router-link>
            <router-link
                v-if="!auth.isAuthenticated"
                to="/#cara-kerja"
                class="py-2 text-sm font-medium text-slate-700 hover:text-[#fc5000]"
                @click="mobileOpen = false"
            >
                Cara Kerja
            </router-link>
            <hr class="border-slate-100 my-1" />
            <template v-if="auth.isAuthenticated">
                <router-link
                    :to="dashboardPath"
                    class="py-2 text-sm font-medium flex items-center gap-2 text-slate-800"
                    @click="mobileOpen = false"
                >
                    <LayoutDashboard class="w-4 h-4 text-[#fc5000]" />
                    Dashboard ({{ auth.userName }})
                </router-link>
                <Button variant="destructive" size="sm" @click="handleLogout" class="w-full mt-2">
                    <LogOut class="w-4 h-4 mr-2" />
                    Keluar
                </Button>
            </template>
            <template v-else>
                <router-link to="/login" @click="mobileOpen = false" class="w-full">
                    <Button variant="outline" class="w-full rounded-full">Masuk</Button>
                </router-link>
                <router-link to="/register" @click="mobileOpen = false" class="w-full">
                    <Button class="w-full bg-[#fc5000] hover:bg-[#e04700] text-white rounded-full">Mulai Gratis</Button>
                </router-link>
            </template>
        </div>
    </nav>
</template>
