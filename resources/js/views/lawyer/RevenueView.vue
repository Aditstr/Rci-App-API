<script setup>
import { onMounted, ref } from 'vue';
import api from '@/services/api';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { Wallet, CheckCircle2, TrendingUp, AlertCircle } from 'lucide-vue-next';

const loading = ref(true);
const error = ref('');
const stats = ref({ total_revenue: 0, monthly_revenue: 0, completed_count: 0 });
const payouts = ref([]);

const formatCurrency = (val) =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(val) || 0);

const formatDate = (iso) => (iso ? new Date(iso).toLocaleString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' }) : '-');

onMounted(async () => {
    loading.value = true;
    error.value = '';
    try {
        const [statsRes, txRes] = await Promise.all([
            api.get('/lawyer/dashboard/stats'),
            api.get('/rci/wallet/transactions', { params: { type: 'payment_release' } }),
        ]);
        stats.value = statsRes.data?.data || stats.value;
        const payload = txRes.data?.data;
        payouts.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat data pendapatan.';
    } finally {
        loading.value = false;
    }
});
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-6xl mx-auto space-y-6">
            <div class="bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                    Keuangan Advokat
                </Badge>
                <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                    PENDAPATAN PROFESIONAL
                </h1>
                <p class="text-sm text-black/60 mt-1">
                    Ringkasan pencairan honorarium advokat dari kasus yang telah selesai.
                </p>
            </div>

            <Alert v-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Gagal Memuat</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                <Card class="p-6 bg-[#070607] text-white border-black/10">
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-xs uppercase tracking-wider font-semibold text-white/70">Total Pendapatan</span>
                        <Wallet class="w-5 h-5 text-[#fc5000]" />
                    </div>
                    <p class="text-2xl font-bold">{{ formatCurrency(stats.total_revenue) }}</p>
                </Card>

                <Card class="p-6 bg-white border border-black/10">
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-xs uppercase tracking-wider font-semibold text-black/60">Bulan Ini</span>
                        <TrendingUp class="w-5 h-5 text-emerald-600" />
                    </div>
                    <p class="text-2xl font-bold text-[#070607]">{{ formatCurrency(stats.monthly_revenue) }}</p>
                </Card>

                <Card class="p-6 bg-white border border-black/10">
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-xs uppercase tracking-wider font-semibold text-black/60">Kasus Selesai</span>
                        <CheckCircle2 class="w-5 h-5 text-[#fc5000]" />
                    </div>
                    <p class="text-2xl font-bold text-[#070607]">{{ stats.completed_count }}</p>
                </Card>
            </div>

            <Card class="bg-white border border-black/10">
                <CardHeader>
                    <CardTitle class="text-lg font-bold text-[#070607]">Riwayat Pencairan Honorarium</CardTitle>
                    <CardDescription>Pencairan escrow yang sudah masuk ke dompet Anda.</CardDescription>
                </CardHeader>
                <CardContent>
                    <div v-if="loading" class="space-y-3">
                        <div v-for="i in 3" :key="i" class="h-14 bg-black/5 rounded-xl animate-pulse" />
                    </div>
                    <div v-else-if="payouts.length === 0" class="py-10 text-center text-sm text-black/50">
                        Belum ada pencairan honorarium.
                    </div>
                    <div v-else class="divide-y divide-black/10">
                        <div v-for="tx in payouts" :key="tx.id" class="py-3.5 flex items-center justify-between gap-4">
                            <div>
                                <p class="text-sm font-medium text-[#070607]">{{ tx.description || 'Pencairan honorarium' }}</p>
                                <p class="text-xs text-black/50">{{ formatDate(tx.created_at) }}</p>
                            </div>
                            <p class="font-bold text-emerald-700 whitespace-nowrap">+{{ formatCurrency(tx.amount) }}</p>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </div>
    </div>
</template>
