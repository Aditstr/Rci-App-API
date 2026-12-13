<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import api from '@/services/api';
import { formatRichText, extractAccountNumber } from '@/utils/format-setting';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Wallet,
    ArrowDownLeft,
    ArrowUpRight,
    Lock,
    Upload,
    Crown,
    RefreshCw,
    AlertCircle,
    CheckCircle2,
    Building2,
    Clock,
    Copy,
    Check,
} from 'lucide-vue-next';

const loading = ref(true);
const error = ref(null);

const summary = ref({
    balance: 0,
    total_income: 0,
    total_spent: 0,
    pending_escrow: 0,
    transactions_count: 0,
});

const transactions = ref([]);
const txFilter = ref('');
const txLoading = ref(false);

const manualTopups = ref([]);
const bankDestination = ref('');
const copiedAccount = ref(false);

const formattedBankDestination = computed(() => formatRichText(bankDestination.value));
const copyableAccountNumber = computed(() => extractAccountNumber(formattedBankDestination.value));

const copyAccountNumber = async () => {
    const text = copyableAccountNumber.value || formattedBankDestination.value;
    if (!text || !navigator.clipboard) return;
    try {
        await navigator.clipboard.writeText(text);
        copiedAccount.value = true;
        setTimeout(() => {
            copiedAccount.value = false;
        }, 2000);
    } catch {
        // Ignore clipboard permission errors on insecure contexts.
    }
};

const amount = ref('');
const bankName = ref('');
const senderName = ref('');
const proofFile = ref(null);
const fileInputKey = ref(0);
const submitting = ref(false);
const submitError = ref('');
const submitSuccess = ref('');

const submittedModalOpen = ref(false);
const lastSubmittedTopup = ref(null);

const approvedModalOpen = ref(false);
const approvedTopup = ref(null);
const rejectedNotice = ref('');
const balanceJustUpdated = ref(false);

const hasPendingTopup = computed(() => manualTopups.value.some((t) => t.status === 'pending_proof'));

let pollTimer = null;
let highlightTimer = null;
let previousPendingMap = new Map();

const presets = [20000, 50000, 100000, 250000];

const formatCurrency = (val) =>
    new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number(val) || 0);

const formatDate = (iso) => {
    if (!iso) return '-';
    return new Date(iso).toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};

const txTypeLabel = (type) => {
    const map = {
        deposit: 'Top-up',
        payment_release: 'Pencairan',
        escrow_hold: 'Escrow',
        subscription_payment: 'Membership',
        refund: 'Refund',
        withdrawal: 'Penarikan',
        admin_fee: 'Biaya Platform',
    };
    return map[type] || type;
};

const isCreditType = (type) => ['deposit', 'payment_release', 'refund'].includes(type);

const topupStatusMeta = (status) => {
    const map = {
        pending_proof: { label: 'Menunggu Verifikasi', cls: 'bg-amber-100 text-amber-800 border-amber-200' },
        completed: { label: 'Disetujui', cls: 'bg-emerald-100 text-emerald-800 border-emerald-200' },
        rejected: { label: 'Ditolak', cls: 'bg-red-100 text-red-800 border-red-200' },
    };
    return map[status] || { label: status, cls: 'bg-slate-100 text-slate-700 border-slate-200' };
};

const canSubmit = computed(() => {
    return Number(amount.value) >= 10000 && bankName.value.trim() && senderName.value.trim() && proofFile.value && !submitting.value;
});

const fetchTransactions = async () => {
    txLoading.value = true;
    try {
        const params = txFilter.value ? { type: txFilter.value } : {};
        const res = await api.get('/rci/wallet/transactions', { params });
        const payload = res.data?.data;
        transactions.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch {
        transactions.value = [];
    } finally {
        txLoading.value = false;
    }
};

const fetchWalletData = async () => {
    loading.value = true;
    error.value = null;
    try {
        const [walletRes, manualRes, bankRes] = await Promise.all([
            api.get('/rci/wallet'),
            api.get('/rci/topup/manual'),
            api.get('/settings/bank_destination').catch(() => ({ data: { data: '' } })),
        ]);

        const w = walletRes.data?.data || {};
        summary.value = {
            balance: w.balance ?? 0,
            total_income: w.total_income ?? 0,
            total_spent: w.total_spent ?? 0,
            pending_escrow: w.pending_escrow ?? 0,
            transactions_count: w.transactions_count ?? 0,
        };

        const mPayload = manualRes.data?.data;
        manualTopups.value = Array.isArray(mPayload?.data) ? mPayload.data : (Array.isArray(mPayload) ? mPayload : []);
        syncPendingTracker(manualTopups.value);
        bankDestination.value = bankRes.data?.data || '';

        await fetchTransactions();
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat data dompet. Silakan coba lagi.';
    } finally {
        loading.value = false;
    }
};

const syncPendingTracker = (list) => {
    const nextMap = new Map();
    for (const item of list) {
        if (item.status === 'pending_proof') {
            nextMap.set(item.id, item);
        }
    }
    previousPendingMap = nextMap;
};

const silentPoll = async () => {
    if (document.visibilityState !== 'visible' || !hasPendingTopup.value) return;

    try {
        const [walletRes, manualRes] = await Promise.all([
            api.get('/rci/wallet'),
            api.get('/rci/topup/manual'),
        ]);

        const mPayload = manualRes.data?.data;
        const latestTopups = Array.isArray(mPayload?.data) ? mPayload.data : (Array.isArray(mPayload) ? mPayload : []);

        let newlyApproved = null;
        let newlyRejected = null;

        for (const item of latestTopups) {
            if (previousPendingMap.has(item.id)) {
                if (item.status === 'completed') newlyApproved = item;
                if (item.status === 'rejected') newlyRejected = item;
            }
        }

        const w = walletRes.data?.data || {};
        summary.value = {
            balance: w.balance ?? summary.value.balance,
            total_income: w.total_income ?? summary.value.total_income,
            total_spent: w.total_spent ?? summary.value.total_spent,
            pending_escrow: w.pending_escrow ?? summary.value.pending_escrow,
            transactions_count: w.transactions_count ?? summary.value.transactions_count,
        };

        manualTopups.value = latestTopups;
        syncPendingTracker(latestTopups);

        if (newlyApproved) {
            approvedTopup.value = newlyApproved;
            approvedModalOpen.value = true;
            balanceJustUpdated.value = true;
            if (highlightTimer) clearTimeout(highlightTimer);
            highlightTimer = setTimeout(() => {
                balanceJustUpdated.value = false;
            }, 4000);
            await fetchTransactions();
        } else if (newlyRejected) {
            rejectedNotice.value = newlyRejected.rejection_reason
                ? `Top-up sebesar ${formatCurrency(newlyRejected.amount)} ditolak admin: ${newlyRejected.rejection_reason}`
                : `Top-up sebesar ${formatCurrency(newlyRejected.amount)} ditolak admin.`;
        }
    } catch {
        // Silent background polling ignores transient network hiccups.
    }
};

const handleVisibilityChange = () => {
    if (document.visibilityState === 'visible' && hasPendingTopup.value) {
        silentPoll();
    }
};

const handleFileChange = (e) => {
    proofFile.value = e.target.files?.[0] || null;
};

const handleManualTopup = async () => {
    submitError.value = '';
    submitSuccess.value = '';

    if (!proofFile.value) {
        submitError.value = 'Bukti transfer wajib diunggah.';
        return;
    }

    submitting.value = true;
    try {
        const fd = new FormData();
        fd.append('amount', String(amount.value));
        fd.append('bank_name', bankName.value.trim());
        fd.append('sender_name', senderName.value.trim());
        fd.append('proof', proofFile.value);

        const submittedAmount = amount.value;
        const submittedBank = bankName.value.trim();
        const submittedSender = senderName.value.trim();

        const res = await api.post('/rci/topup/manual', fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });

        submitSuccess.value = res.data?.message || 'Bukti transfer berhasil dikirim. Menunggu verifikasi admin.';
        lastSubmittedTopup.value = {
            amount: res.data?.data?.amount ?? submittedAmount,
            bank_name: res.data?.data?.bank_name ?? submittedBank,
            sender_name: res.data?.data?.sender_name ?? submittedSender,
        };
        submittedModalOpen.value = true;

        amount.value = '';
        bankName.value = '';
        senderName.value = '';
        proofFile.value = null;
        fileInputKey.value += 1;

        await fetchWalletData();
    } catch (err) {
        const errors = err.response?.data?.errors;
        if (errors) {
            submitError.value = Object.values(errors).flat()[0] || 'Data top-up tidak valid.';
        } else {
            submitError.value = err.response?.data?.message || 'Gagal mengirim bukti transfer.';
        }
    } finally {
        submitting.value = false;
    }
};

onMounted(async () => {
    await fetchWalletData();
    pollTimer = setInterval(silentPoll, 8000);
    document.addEventListener('visibilitychange', handleVisibilityChange);
});

onBeforeUnmount(() => {
    if (pollTimer) clearInterval(pollTimer);
    if (highlightTimer) clearTimeout(highlightTimer);
    document.removeEventListener('visibilitychange', handleVisibilityChange);
});
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-7xl mx-auto space-y-8">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <div>
                    <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                        Dompet Klien
                    </Badge>
                    <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                        SALDO &amp; TOP-UP MANUAL
                    </h1>
                    <p class="text-sm text-black/60 mt-1">
                        Kelola saldo untuk membership dan pembayaran kasus melalui transfer manual yang diverifikasi admin.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <router-link to="/client/membership">
                        <Button variant="outline" class="gap-2 rounded-full border-black/20 min-h-[44px]">
                            <Crown class="w-4 h-4 text-[#fc5000]" />
                            Membership
                        </Button>
                    </router-link>
                    <Button variant="ghost" @click="fetchWalletData" :disabled="loading" class="gap-2 rounded-full min-h-[44px]">
                        <RefreshCw class="w-4 h-4" :class="{ 'animate-spin': loading }" />
                        Muat Ulang
                    </Button>
                </div>
            </div>

            <Alert v-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Gagal Memuat Dompet</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <Alert v-if="rejectedNotice" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Top-up Ditolak Admin</AlertTitle>
                <AlertDescription>{{ rejectedNotice }}</AlertDescription>
            </Alert>

            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <Card
                    class="p-6 bg-[#070607] text-white border-black/10 transition-all duration-300"
                    :class="balanceJustUpdated ? 'ring-4 ring-emerald-400/70' : ''"
                >
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-xs uppercase tracking-wider font-semibold text-white/70">Saldo Tersedia</span>
                        <Wallet class="w-5 h-5 text-[#fc5000]" />
                    </div>
                    <p v-if="loading" class="h-8 w-32 bg-white/10 rounded animate-pulse" />
                    <p v-else class="text-2xl sm:text-3xl font-bold tracking-tight">{{ formatCurrency(summary.balance) }}</p>
                    <p v-if="balanceJustUpdated" class="text-xs text-emerald-300 mt-1.5 font-medium">
                        Saldo baru saja diperbarui
                    </p>
                </Card>

                <Card class="p-6 bg-white border border-black/10">
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-xs uppercase tracking-wider font-semibold text-black/60">Total Masuk</span>
                        <ArrowDownLeft class="w-5 h-5 text-emerald-600" />
                    </div>
                    <p v-if="loading" class="h-8 w-28 bg-black/5 rounded animate-pulse" />
                    <p v-else class="text-2xl font-bold text-[#070607]">{{ formatCurrency(summary.total_income) }}</p>
                </Card>

                <Card class="p-6 bg-white border border-black/10">
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-xs uppercase tracking-wider font-semibold text-black/60">Total Terpakai</span>
                        <ArrowUpRight class="w-5 h-5 text-slate-700" />
                    </div>
                    <p v-if="loading" class="h-8 w-28 bg-black/5 rounded animate-pulse" />
                    <p v-else class="text-2xl font-bold text-[#070607]">{{ formatCurrency(summary.total_spent) }}</p>
                </Card>

                <Card class="p-6 bg-white border border-black/10">
                    <div class="flex items-center justify-between mb-3">
                        <span class="text-xs uppercase tracking-wider font-semibold text-black/60">Escrow Tertahan</span>
                        <Lock class="w-5 h-5 text-amber-600" />
                    </div>
                    <p v-if="loading" class="h-8 w-28 bg-black/5 rounded animate-pulse" />
                    <p v-else class="text-2xl font-bold text-[#070607]">{{ formatCurrency(summary.pending_escrow) }}</p>
                </Card>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                <Card class="lg:col-span-5 bg-white border border-black/10">
                    <CardHeader>
                        <CardTitle class="text-xl font-bold text-[#070607]">Top-up Saldo (Transfer Manual)</CardTitle>
                        <CardDescription>
                            Transfer ke rekening resmi RCI lalu unggah bukti transfer. Admin akan memverifikasi maksimal 1x24 jam.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-5">
                        <div class="p-4 rounded-xl bg-[#f7f6f2] border border-black/10 space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <div class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-black/70">
                                    <Building2 class="w-4 h-4 text-[#fc5000]" />
                                    Rekening Tujuan RCI
                                </div>
                                <button
                                    v-if="formattedBankDestination"
                                    type="button"
                                    @click="copyAccountNumber"
                                    class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-medium bg-white border border-black/15 text-[#070607] hover:border-[#fc5000] hover:text-[#fc5000] transition-colors cursor-pointer"
                                >
                                    <Check v-if="copiedAccount" class="w-3.5 h-3.5 text-emerald-600" />
                                    <Copy v-else class="w-3.5 h-3.5" />
                                    {{ copiedAccount ? 'Tersalin' : (copyableAccountNumber ? 'Salin No. Rek' : 'Salin') }}
                                </button>
                            </div>
                            <p class="text-sm font-semibold text-[#070607] whitespace-pre-line leading-relaxed">
                                {{ formattedBankDestination || 'Hubungi admin RCI untuk nomor rekening tujuan terbaru.' }}
                            </p>
                        </div>

                        <Alert v-if="submitSuccess" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                            <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                            <AlertTitle>Berhasil Dikirim</AlertTitle>
                            <AlertDescription>{{ submitSuccess }}</AlertDescription>
                        </Alert>

                        <Alert v-if="submitError" variant="destructive">
                            <AlertCircle class="w-4 h-4" />
                            <AlertTitle>Gagal Mengirim</AlertTitle>
                            <AlertDescription>{{ submitError }}</AlertDescription>
                        </Alert>

                        <form @submit.prevent="handleManualTopup" class="space-y-4">
                            <div class="space-y-2">
                                <label for="topup-amount" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Nominal Top-up (Min. Rp 10.000)
                                </label>
                                <Input
                                    id="topup-amount"
                                    v-model="amount"
                                    type="number"
                                    min="10000"
                                    max="100000000"
                                    step="1000"
                                    placeholder="Contoh: 50000"
                                    required
                                />
                                <div class="flex flex-wrap gap-2 pt-1">
                                    <button
                                        v-for="p in presets"
                                        :key="p"
                                        type="button"
                                        @click="amount = p"
                                        class="px-3 py-1.5 rounded-full text-xs font-medium border border-black/15 hover:border-[#fc5000] hover:text-[#fc5000] transition-colors min-h-[36px] cursor-pointer"
                                        :class="Number(amount) === p ? 'bg-[#fc5000] text-white border-[#fc5000]' : 'bg-white text-black/70'"
                                    >
                                        {{ formatCurrency(p) }}
                                    </button>
                                </div>
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div class="space-y-1.5">
                                    <label for="bank-name" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                        Bank Pengirim
                                    </label>
                                    <Input id="bank-name" v-model="bankName" type="text" placeholder="BCA / BRI / Mandiri" required />
                                </div>
                                <div class="space-y-1.5">
                                    <label for="sender-name" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                        Nama Pengirim
                                    </label>
                                    <Input id="sender-name" v-model="senderName" type="text" placeholder="Sesuai rekening" required />
                                </div>
                            </div>

                            <div class="space-y-1.5">
                                <label for="proof-file" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Bukti Transfer (JPG/PNG/PDF maks. 5MB)
                                </label>
                                <input
                                    :key="fileInputKey"
                                    id="proof-file"
                                    type="file"
                                    accept=".jpg,.jpeg,.png,.pdf"
                                    required
                                    @change="handleFileChange"
                                    class="block w-full text-sm text-black/70 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-[#f7f6f2] file:text-[#070607] hover:file:bg-black/10 border border-black/15 rounded-lg p-1.5 bg-white"
                                />
                            </div>

                            <Button type="submit" :disabled="!canSubmit" class="w-full min-h-[48px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white gap-2">
                                <Upload class="w-4 h-4" />
                                {{ submitting ? 'Mengirim Bukti...' : 'Kirim Bukti Transfer' }}
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <div class="lg:col-span-7 space-y-6">
                    <Card class="bg-white border border-black/10">
                        <CardHeader class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                            <div>
                                <CardTitle class="text-lg font-bold text-[#070607]">Status Top-up Manual</CardTitle>
                                <CardDescription>Daftar pengajuan transfer manual Anda.</CardDescription>
                            </div>
                            <span
                                v-if="hasPendingTopup"
                                class="inline-flex items-center gap-1.5 text-xs font-medium text-amber-800 bg-amber-50 border border-amber-200 px-3 py-1 rounded-full self-start sm:self-center"
                            >
                                <span class="h-2 w-2 rounded-full bg-amber-500 animate-pulse" />
                                Memantau verifikasi otomatis
                            </span>
                        </CardHeader>
                        <CardContent>
                            <div v-if="loading" class="space-y-3">
                                <div v-for="i in 2" :key="i" class="h-16 bg-black/5 rounded-xl animate-pulse" />
                            </div>
                            <div v-else-if="manualTopups.length === 0" class="py-8 text-center text-sm text-black/50">
                                Belum ada pengajuan top-up manual.
                            </div>
                            <div v-else class="divide-y divide-black/10">
                                <div v-for="item in manualTopups" :key="item.id" class="py-3.5 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                    <div>
                                        <p class="font-semibold text-[#070607]">{{ formatCurrency(item.amount) }}</p>
                                        <p class="text-xs text-black/60">
                                            {{ item.bank_name }} - {{ item.sender_name }} | {{ formatDate(item.created_at) }}
                                        </p>
                                        <p v-if="item.rejection_reason" class="text-xs text-red-700 mt-1">
                                            Alasan ditolak: {{ item.rejection_reason }}
                                        </p>
                                    </div>
                                    <span class="inline-flex items-center self-start sm:self-center px-2.5 py-1 rounded-full text-xs font-medium border" :class="topupStatusMeta(item.status).cls">
                                        {{ topupStatusMeta(item.status).label }}
                                    </span>
                                </div>
                            </div>
                        </CardContent>
                    </Card>

                    <Card class="bg-white border border-black/10">
                        <CardHeader class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <CardTitle class="text-lg font-bold text-[#070607]">Riwayat Transaksi Dompet</CardTitle>
                                <CardDescription>Semua mutasi saldo masuk dan keluar.</CardDescription>
                            </div>
                            <select
                                v-model="txFilter"
                                @change="fetchTransactions"
                                aria-label="Filter tipe transaksi"
                                class="h-10 rounded-lg border border-black/15 bg-white px-3 text-sm text-[#070607]"
                            >
                                <option value="">Semua Tipe</option>
                                <option value="deposit">Top-up</option>
                                <option value="subscription_payment">Membership</option>
                                <option value="escrow_hold">Escrow</option>
                                <option value="refund">Refund</option>
                            </select>
                        </CardHeader>
                        <CardContent>
                            <div v-if="loading || txLoading" class="space-y-3">
                                <div v-for="i in 3" :key="i" class="h-14 bg-black/5 rounded-xl animate-pulse" />
                            </div>
                            <div v-else-if="transactions.length === 0" class="py-10 text-center text-sm text-black/50">
                                Belum ada transaksi dompet.
                            </div>
                            <div v-else class="divide-y divide-black/10">
                                <div v-for="tx in transactions" :key="tx.id" class="py-3.5 flex items-start justify-between gap-4">
                                    <div class="min-w-0">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <Badge variant="outline" class="text-xs">{{ txTypeLabel(tx.type) }}</Badge>
                                            <span v-if="tx.status === 'pending'" class="inline-flex items-center gap-1 text-xs text-amber-700">
                                                <Clock class="w-3 h-3" /> Pending
                                            </span>
                                        </div>
                                        <p class="text-sm text-[#070607] mt-1 break-words">{{ tx.description || txTypeLabel(tx.type) }}</p>
                                        <p class="text-xs text-black/50 mt-0.5">{{ formatDate(tx.created_at) }}</p>
                                    </div>
                                    <p class="font-semibold text-sm whitespace-nowrap" :class="isCreditType(tx.type) ? 'text-emerald-700' : 'text-[#070607]'">
                                        {{ isCreditType(tx.type) ? '+' : '-' }}{{ formatCurrency(tx.amount) }}
                                    </p>
                                </div>
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </div>

        <!-- Pop-up Konfirmasi Bukti Transfer Terkirim -->
        <Dialog v-model:open="submittedModalOpen">
            <DialogContent class="sm:max-w-md bg-white">
                <DialogHeader>
                    <div class="w-12 h-12 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center mb-3">
                        <CheckCircle2 class="w-6 h-6" />
                    </div>
                    <DialogTitle class="text-xl font-bold text-[#070607]">
                        Bukti Transfer Berhasil Dikirim
                    </DialogTitle>
                    <DialogDescription class="text-sm text-black/65">
                        Tim admin RCI akan segera memeriksa mutasi Anda. Halaman ini memantau status secara otomatis, jadi Anda tidak perlu me-refresh untuk melihat saldo masuk.
                    </DialogDescription>
                </DialogHeader>

                <div v-if="lastSubmittedTopup" class="p-4 rounded-xl bg-[#f7f6f2] border border-black/10 space-y-2 text-sm">
                    <div class="flex justify-between gap-2">
                        <span class="text-black/60">Nominal</span>
                        <span class="font-bold text-[#070607]">{{ formatCurrency(lastSubmittedTopup.amount) }}</span>
                    </div>
                    <div class="flex justify-between gap-2">
                        <span class="text-black/60">Pengirim</span>
                        <span class="font-medium text-[#070607]">{{ lastSubmittedTopup.bank_name }} - {{ lastSubmittedTopup.sender_name }}</span>
                    </div>
                    <div class="flex justify-between gap-2">
                        <span class="text-black/60">Status</span>
                        <span class="font-semibold text-amber-700">Menunggu Verifikasi Admin</span>
                    </div>
                </div>

                <DialogFooter>
                    <Button @click="submittedModalOpen = false" class="w-full min-h-[44px] rounded-full bg-[#070607] hover:bg-black/85 text-white">
                        Mengerti
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <!-- Pop-up Otomatis Saat Admin Menyetujui Top-up -->
        <Dialog v-model:open="approvedModalOpen">
            <DialogContent class="sm:max-w-md bg-white">
                <DialogHeader>
                    <div class="w-12 h-12 rounded-full bg-emerald-100 text-emerald-700 flex items-center justify-center mb-3">
                        <CheckCircle2 class="w-6 h-6" />
                    </div>
                    <DialogTitle class="text-xl font-bold text-[#070607]">
                        Top-up Disetujui Admin
                    </DialogTitle>
                    <DialogDescription class="text-sm text-black/65">
                        Saldo sebesar <strong>{{ formatCurrency(approvedTopup?.amount) }}</strong> telah ditambahkan ke dompet RCI Anda secara otomatis.
                    </DialogDescription>
                </DialogHeader>

                <div class="p-4 rounded-xl bg-[#070607] text-white flex items-center justify-between">
                    <span class="text-xs uppercase tracking-wider text-white/70">Saldo Sekarang</span>
                    <span class="text-xl font-bold">{{ formatCurrency(summary.balance) }}</span>
                </div>

                <DialogFooter class="flex flex-col sm:flex-row gap-2">
                    <router-link to="/client/membership" class="w-full sm:w-auto" @click="approvedModalOpen = false">
                        <Button class="w-full min-h-[44px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white gap-2">
                            <Crown class="w-4 h-4" />
                            Buka Membership
                        </Button>
                    </router-link>
                    <Button variant="outline" @click="approvedModalOpen = false" class="w-full sm:w-auto min-h-[44px] rounded-full">
                        Tutup
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </div>
</template>
