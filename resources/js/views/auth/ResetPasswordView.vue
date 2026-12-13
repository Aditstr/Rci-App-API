<script setup>
import { ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { AlertCircle, CheckCircle2 } from 'lucide-vue-next';

const route = useRoute();
const router = useRouter();

const token = ref(String(route.query.token || ''));
const email = ref(String(route.query.email || ''));
const password = ref('');
const passwordConfirmation = ref('');
const loading = ref(false);
const message = ref('');
const error = ref('');

const handleReset = async () => {
    error.value = '';
    message.value = '';
    if (password.value !== passwordConfirmation.value) {
        error.value = 'Konfirmasi kata sandi tidak cocok.';
        return;
    }

    loading.value = true;
    try {
        const res = await api.post('/auth/reset-password', {
            token: token.value,
            email: email.value.trim(),
            password: password.value,
            password_confirmation: passwordConfirmation.value,
        });
        message.value = res.data?.message || 'Kata sandi berhasil diperbarui. Mengalihkan ke halaman masuk...';
        setTimeout(() => router.push('/login'), 1500);
    } catch (err) {
        const errors = err.response?.data?.errors;
        error.value = errors ? Object.values(errors).flat()[0] : (err.response?.data?.message || 'Gagal mereset kata sandi.');
    } finally {
        loading.value = false;
    }
};
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] flex flex-col items-center justify-center p-4 sm:p-8">
        <router-link to="/" class="flex items-center gap-3 mb-8 no-underline">
            <img src="/images/rci-logo.jpg" alt="RCI" class="w-14 h-14 rounded-2xl object-contain bg-white p-1 shadow-md" />
            <span class="font-display text-3xl font-bold tracking-tight text-[#070607]">RCI</span>
        </router-link>

        <Card class="w-full max-w-md bg-[#f7f6f2] p-2 sm:p-4 rounded-[36px] shadow-xl border-black/10">
            <CardHeader class="space-y-1">
                <CardTitle class="font-display text-2xl font-bold tracking-tight text-[#070607]">
                    ATUR ULANG KATA SANDI
                </CardTitle>
                <CardDescription>
                    Buat kata sandi baru minimal 8 karakter untuk akun Anda.
                </CardDescription>
            </CardHeader>
            <CardContent class="space-y-4">
                <Alert v-if="message" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                    <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                    <AlertDescription>{{ message }}</AlertDescription>
                </Alert>
                <Alert v-if="error" variant="destructive">
                    <AlertCircle class="w-4 h-4" />
                    <AlertDescription>{{ error }}</AlertDescription>
                </Alert>

                <form @submit.prevent="handleReset" class="space-y-4">
                    <div class="space-y-1.5">
                        <label for="rp-email" class="text-xs font-semibold uppercase tracking-wider text-black/70">Email</label>
                        <Input id="rp-email" v-model="email" type="email" required />
                    </div>
                    <div class="space-y-1.5">
                        <label for="rp-pass" class="text-xs font-semibold uppercase tracking-wider text-black/70">Kata Sandi Baru</label>
                        <Input id="rp-pass" v-model="password" type="password" minlength="8" required />
                    </div>
                    <div class="space-y-1.5">
                        <label for="rp-pass-conf" class="text-xs font-semibold uppercase tracking-wider text-black/70">Konfirmasi Kata Sandi</label>
                        <Input id="rp-pass-conf" v-model="passwordConfirmation" type="password" minlength="8" required />
                    </div>
                    <Button type="submit" :disabled="loading || !token" class="w-full min-h-[46px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white">
                        {{ loading ? 'Memproses...' : 'Simpan Kata Sandi Baru' }}
                    </Button>
                </form>
            </CardContent>
        </Card>
    </div>
</template>
