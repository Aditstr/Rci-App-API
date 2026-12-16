<script setup>
import { ref, onMounted } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Loader2, CheckCircle2, AlertCircle } from 'lucide-vue-next';

const router = useRouter();
const route = useRoute();
const auth = useAuthStore();

const state = ref('loading'); // 'loading' | 'success' | 'error'
const errorMessage = ref('Terjadi kesalahan saat login dengan Google.');

const errorMessages = {
    google_auth_failed: 'Autentikasi Google gagal. Pastikan Anda mengizinkan akses yang diminta.',
    account_suspended: 'Akun Anda sedang dinonaktifkan karena pemeriksaan kepatuhan. Silakan hubungi admin RCI.',
};

const dashboardFor = (role) => {
    if (role === 'paralegal') return '/paralegal';
    if (role === 'lawyer') return '/lawyer';
    return '/client';
};

onMounted(async () => {
    const hashParams = new URLSearchParams(window.location.hash.replace(/^#/, ''));
    const token = hashParams.get('token') || (typeof route.query.token === 'string' ? route.query.token : null);
    const error = hashParams.get('error') || (typeof route.query.error === 'string' ? route.query.error : null);

    // Strip token/error from address bar and browser history immediately.
    window.history.replaceState(window.history.state, '', window.location.pathname);

    if (error) {
        errorMessage.value = errorMessages[error] || 'Terjadi kesalahan saat login dengan Google. Silakan coba lagi.';
        state.value = 'error';
        return;
    }

    if (!token) {
        router.replace({ name: 'login' });
        return;
    }

    auth.setToken(token);
    await auth.fetchUser();

    if (!auth.token || !auth.user) {
        errorMessage.value = 'Sesi login Google tidak valid atau sudah kedaluwarsa. Silakan coba masuk kembali.';
        state.value = 'error';
        return;
    }

    state.value = 'success';
    const dest = dashboardFor(auth.user.role);
    setTimeout(() => router.replace(dest), 900);
});
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] flex flex-col items-center justify-center p-4 sm:p-8">
        <router-link to="/" class="flex items-center gap-3 mb-8 no-underline">
            <img src="/images/rci-logo.jpg" alt="RCI" class="w-14 h-14 rounded-2xl object-contain bg-white p-1 shadow-md" />
            <span class="font-display text-3xl font-bold tracking-tight text-[#070607]">RCI</span>
        </router-link>

        <Card class="w-full max-w-md bg-[#f7f6f2] p-2 sm:p-4 rounded-[36px] shadow-xl border-black/10">
            <CardHeader class="space-y-2 text-center">
                <CheckCircle2 v-if="state === 'success'" class="w-12 h-12 mx-auto text-[#fc5000]" />
                <AlertCircle v-else-if="state === 'error'" class="w-12 h-12 mx-auto text-red-600" />
                <Loader2 v-else class="w-12 h-12 mx-auto text-[#fc5000] animate-spin" />

                <CardTitle
                    class="font-display text-2xl font-bold tracking-tight"
                    :class="state === 'error' ? 'text-red-600' : 'text-[#070607]'"
                >
                    {{ state === 'success' ? 'LOGIN BERHASIL!' : state === 'error' ? 'LOGIN GAGAL' : 'MEMPROSES LOGIN' }}
                </CardTitle>

                <CardDescription>
                    {{
                        state === 'success'
                            ? 'Mengalihkan ke dashboard Anda...'
                            : state === 'error'
                            ? errorMessage
                            : 'Menghubungkan akun Google Anda...'
                    }}
                </CardDescription>
            </CardHeader>

            <CardContent v-if="state === 'error'" class="pt-0 pb-4 flex justify-center">
                <router-link to="/login">
                    <Button class="rounded-full min-h-[44px] px-6 bg-[#fc5000] hover:bg-[#e04700] text-white">
                        Kembali ke Halaman Masuk
                    </Button>
                </router-link>
            </CardContent>
        </Card>
    </div>
</template>
