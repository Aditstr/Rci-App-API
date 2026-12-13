<script setup>
import { ref } from 'vue';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Card, CardHeader, CardTitle, CardDescription, CardContent, CardFooter } from '@/components/ui/card';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { AlertCircle, CheckCircle2 } from 'lucide-vue-next';

const email = ref('');
const loading = ref(false);
const message = ref('');
const error = ref('');

const handleSubmit = async () => {
    loading.value = true;
    message.value = '';
    error.value = '';
    try {
        const res = await api.post('/auth/forgot-password', { email: email.value.trim() });
        message.value = res.data?.message || 'Jika email terdaftar, link reset kata sandi telah dikirim.';
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal mengirim permintaan reset kata sandi.';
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
                    LUPA KATA SANDI
                </CardTitle>
                <CardDescription>
                    Masukkan email akun RCI Anda untuk menerima tautan pengaturan ulang kata sandi.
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

                <form @submit.prevent="handleSubmit" class="space-y-4">
                    <div class="space-y-1.5">
                        <label for="fp-email" class="text-xs font-semibold uppercase tracking-wider text-black/70">Email</label>
                        <Input id="fp-email" v-model="email" type="email" placeholder="nama@email.com" required />
                    </div>
                    <Button type="submit" :disabled="loading" class="w-full min-h-[46px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white">
                        {{ loading ? 'Mengirim...' : 'Kirim Tautan Reset' }}
                    </Button>
                </form>
            </CardContent>
            <CardFooter class="justify-center">
                <router-link to="/login" class="text-sm font-medium text-[#fc5000] hover:underline">
                    Kembali ke Masuk
                </router-link>
            </CardFooter>
        </Card>
    </div>
</template>
