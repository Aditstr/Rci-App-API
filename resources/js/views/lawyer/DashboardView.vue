<script setup>
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import {
    Scale,
    Briefcase,
    CheckCircle2,
    Wallet,
    Star,
    RefreshCw,
    AlertCircle,
    ArrowRight,
    ShieldAlert,
} from 'lucide-vue-next';

const router = useRouter();
const auth = useAuthStore();

const loading = ref(true);
const error = ref('');
const verificationStatus = ref('approved');
const stats = ref({
    new_referrals_count: 0,
    active_cases_count: 0,
    completed_count: 0,
    total_revenue: 0,
    monthly_revenue: 0,
    rating: 0,
});
const cases = ref([]);

const quoteTarget = ref(null);
const proposedFee = ref('');
const feeNotes = ref('');
const quoting = ref(false);
const quoteMsg = ref('');
const quoteErr = ref('');

const formatCurrency = (val) =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(val) || 0);

const fetchDashboard = async () => {
    loading.value = true;
    error.value = '';
    try {
        const profRes = await api.get('/profile');
        const user = profRes.data?.data || profRes.data;
        verificationStatus.value = user?.expert_profile?.verification_status || 'pending';

        if (verificationStatus.value !== 'approved') {
            loading.value = false;
            return;
        }

        const [statsRes, casesRes] = await Promise.all([
            api.get('/lawyer/dashboard/stats'),
            api.get('/expert/cases'),
        ]);

        stats.value = statsRes.data?.data || stats.value;
        const payload = casesRes.data?.data;
        cases.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat dashboard advokat.';
    } finally {
        loading.value = false;
    }
};

const openQuote = (item) => {
    quoteTarget.value = item;
    proposedFee.value = item.proposed_fee ? String(Math.round(Number(item.proposed_fee))) : '';
    feeNotes.value = item.fee_notes || '';
    quoteMsg.value = '';
    quoteErr.value = '';
};

const submitQuote = async () => {
    if (!quoteTarget.value || !proposedFee.value) return;
    quoting.value = true;
    quoteMsg.value = '';
    quoteErr.value = '';
    try {
        await api.post(`/lawyer/cases/${quoteTarget.value.id}/quote`, {
            proposed_fee: Number(proposedFee.value),
            fee_notes: feeNotes.value.trim() || null,
        });
        quoteMsg.value = `Penawaran untuk "${quoteTarget.value.title}" berhasil dikirim ke klien.`;
        quoteTarget.value = null;
        await fetchDashboard();
    } catch (err) {
        quoteErr.value = err.response?.data?.message || 'Gagal mengirim penawaran.';
    } finally {
        quoting.value = false;
    }
};

onMounted(fetchDashboard);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-7xl mx-auto space-y-8">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <div>
                    <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                        Workspace Advokat
                    </Badge>
                    <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                        DASHBOARD ADVOKAT, <span class="text-[#fc5000]">{{ auth.userName.toUpperCase() }}</span>
                    </h1>
                    <p class="text-sm text-black/60 mt-1">
                        Kelola rujukan eskalasi dari paralegal, kirim penawaran jasa, dan pantau pendapatan Anda.
                    </p>
                </div>

                <Button variant="ghost" @click="fetchDashboard" :disabled="loading" class="gap-2 rounded-full min-h-[44px] self-start sm:self-center">
                    <RefreshCw class="w-4 h-4" :class="{ 'animate-spin': loading }" />
                    Muat Ulang
                </Button>
            </div>

            <div v-if="loading" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div v-for="i in 4" :key="i" class="h-28 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <Card v-else-if="verificationStatus !== 'approved'" class="bg-white border border-amber-200 p-8 text-center space-y-4">
                <ShieldAlert class="w-12 h-12 mx-auto text-amber-600" />
                <h2 class="text-xl font-bold text-[#070607]">Verifikasi Advokat Belum Selesai</h2>
                <p class="text-sm text-black/65 max-w-md mx-auto">
                    Unggah BAS (Berita Acara Sumpah) Anda agar admin dapat menyetujui akun advokat Anda.
                </p>
                <Button @click="router.push('/lawyer/verification')" class="rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px] px-6">
                    Buka Halaman Verifikasi BAS
                </Button>
            </Card>

            <template v-else>
                <Alert v-if="error" variant="destructive">
                    <AlertCircle class="w-4 h-4" />
                    <AlertDescription>{{ error }}</AlertDescription>
                </Alert>

                <Alert v-if="quoteMsg" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                    <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                    <AlertDescription>{{ quoteMsg }}</AlertDescription>
                </Alert>

                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                    <Card class="p-6 bg-white border border-black/10">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs uppercase tracking-wider font-semibold text-black/60">Rujukan Baru</span>
                            <Scale class="w-5 h-5 text-[#fc5000]" />
                        </div>
                        <p class="text-3xl font-bold text-[#070607]">{{ stats.new_referrals_count }}</p>
                    </Card>

                    <Card class="p-6 bg-white border border-black/10">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs uppercase tracking-wider font-semibold text-black/60">Kasus Aktif</span>
                            <Briefcase class="w-5 h-5 text-slate-700" />
                        </div>
                        <p class="text-3xl font-bold text-[#070607]">{{ stats.active_cases_count }}</p>
                    </Card>

                    <Card class="p-6 bg-[#070607] text-white border-black/10">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs uppercase tracking-wider font-semibold text-white/70">Total Pendapatan</span>
                            <Wallet class="w-5 h-5 text-[#fc5000]" />
                        </div>
                        <p class="text-2xl font-bold">{{ formatCurrency(stats.total_revenue) }}</p>
                    </Card>

                    <Card class="p-6 bg-white border border-black/10">
                        <div class="flex items-center justify-between mb-3">
                            <span class="text-xs uppercase tracking-wider font-semibold text-black/60">Rating Klien</span>
                            <Star class="w-5 h-5 text-amber-500" />
                        </div>
                        <p class="text-3xl font-bold text-[#070607]">{{ Number(stats.rating || 0).toFixed(1) }}</p>
                    </Card>
                </div>

                <Card v-if="quoteTarget" class="bg-white border border-orange-200">
                    <CardHeader>
                        <CardTitle class="text-lg font-bold text-[#070607]">Kirim Penawaran (Quotation)</CardTitle>
                        <CardDescription>Kasus: {{ quoteTarget.title }} ({{ quoteTarget.case_number }})</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <Alert v-if="quoteErr" variant="destructive">
                            <AlertCircle class="w-4 h-4" />
                            <AlertDescription>{{ quoteErr }}</AlertDescription>
                        </Alert>

                        <form @submit.prevent="submitQuote" class="space-y-4">
                            <div class="space-y-1.5">
                                <label for="quote-fee" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Biaya Penawaran (IDR, min. Rp 1.000)
                                </label>
                                <Input id="quote-fee" v-model="proposedFee" type="number" min="1000" step="1000" required />
                            </div>
                            <div class="space-y-1.5">
                                <label for="quote-notes" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Catatan / Ruang Lingkup (Opsional)
                                </label>
                                <Textarea id="quote-notes" v-model="feeNotes" rows="3" placeholder="Rincian layanan hukum yang dicakup..." />
                            </div>
                            <div class="flex justify-end gap-2">
                                <Button type="button" variant="outline" @click="quoteTarget = null" class="rounded-full min-h-[44px]">Batal</Button>
                                <Button type="submit" :disabled="quoting" class="rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px] px-6">
                                    {{ quoting ? 'Mengirim...' : 'Kirim Penawaran' }}
                                </Button>
                            </div>
                        </form>
                    </CardContent>
                </Card>

                <Card class="bg-white border border-black/10">
                    <CardHeader class="flex flex-row items-center justify-between gap-2">
                        <div>
                            <CardTitle class="text-lg font-bold text-[#070607]">Kasus Ditugaskan &amp; Eskalasi</CardTitle>
                            <CardDescription>Daftar kasus yang menjadi tanggung jawab Anda.</CardDescription>
                        </div>
                        <router-link to="/lawyer/cases" class="text-sm font-semibold text-[#fc5000] hover:underline">
                            Lihat Semua
                        </router-link>
                    </CardHeader>
                    <CardContent>
                        <div v-if="cases.length === 0" class="py-10 text-center text-sm text-black/50">
                            Belum ada kasus yang dieskalasi kepada Anda.
                        </div>
                        <div v-else class="divide-y divide-black/10">
                            <div v-for="c in cases" :key="c.id" class="py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                                <div class="space-y-1 min-w-0">
                                    <div class="flex items-center gap-2 flex-wrap">
                                        <span class="text-xs font-mono text-black/50">{{ c.case_number }}</span>
                                        <Badge variant="outline" class="text-xs">{{ c.status }}</Badge>
                                        <Badge v-if="c.quotation_status" variant="outline" class="text-xs">
                                            Quotation: {{ c.quotation_status }}
                                        </Badge>
                                    </div>
                                    <p class="font-bold text-[#070607] truncate">{{ c.title }}</p>
                                    <p class="text-xs text-black/55">Klien: {{ c.client?.name || '-' }}</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2 shrink-0">
                                    <Button
                                        v-if="!['completed', 'cancelled', 'dispute'].includes(c.status)"
                                        size="sm"
                                        variant="outline"
                                        @click="openQuote(c)"
                                        class="rounded-full min-h-[40px]"
                                    >
                                        Beri Penawaran
                                    </Button>
                                    <router-link :to="`/lawyer/cases/${c.id}`">
                                        <Button size="sm" class="gap-1.5 rounded-full bg-[#070607] hover:bg-black/80 text-white min-h-[40px]">
                                            Detail
                                            <ArrowRight class="w-4 h-4" />
                                        </Button>
                                    </router-link>
                                </div>
                            </div>
                        </div>
                    </CardContent>
                </Card>
            </template>
        </div>
    </div>
</template>
