<script setup>
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { Briefcase, RefreshCw, AlertCircle, CheckCircle2, Clock } from 'lucide-vue-next';

const router = useRouter();

const loading = ref(true);
const error = ref('');
const actionMessage = ref('');
const actionError = ref('');
const cases = ref([]);
const categoryFilter = ref('');
const applyingId = ref(null);

const categories = [
    { value: '', label: 'Semua Kategori' },
    { value: 'general', label: 'Perdata / Umum' },
    { value: 'criminal', label: 'Pidana' },
    { value: 'family', label: 'Keluarga' },
    { value: 'corporate', label: 'Perusahaan' },
    { value: 'property', label: 'Properti' },
    { value: 'labor', label: 'Ketenagakerjaan' },
    { value: 'tax', label: 'Pajak' },
    { value: 'intellectual_property', label: 'Kekayaan Intelektual' },
    { value: 'immigration', label: 'Imigrasi' },
];

const formatDate = (iso) => {
    if (!iso) return '-';
    return new Date(iso).toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    });
};

const fetchMarketplace = async () => {
    loading.value = true;
    error.value = '';
    try {
        const params = categoryFilter.value ? { category: categoryFilter.value } : {};
        const res = await api.get('/paralegal/marketplace', { params });
        const payload = res.data?.data;
        cases.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat marketplace kasus.';
    } finally {
        loading.value = false;
    }
};

const handleApply = async (item) => {
    if (!confirm(`Ambil kasus "${item.title}" untuk Anda tangani?`)) return;
    actionMessage.value = '';
    actionError.value = '';
    applyingId.value = item.id;
    try {
        await api.post(`/paralegal/marketplace/${item.id}/apply`);
        actionMessage.value = `Kasus "${item.title}" berhasil ditugaskan ke Anda.`;
        await fetchMarketplace();
    } catch (err) {
        actionError.value = err.response?.data?.message || 'Gagal mengambil kasus. Mungkin sudah diambil paralegal lain.';
        await fetchMarketplace();
    } finally {
        applyingId.value = null;
    }
};

onMounted(fetchMarketplace);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-6xl mx-auto space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <div>
                    <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                        Workspace Paralegal
                    </Badge>
                    <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                        JOB MARKETPLACE
                    </h1>
                    <p class="text-sm text-black/60 mt-1">
                        Pilih kasus terbuka dari klien yang siap ditangani. Siapa cepat dia yang ditugaskan.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <select
                        v-model="categoryFilter"
                        @change="fetchMarketplace"
                        aria-label="Filter kategori kasus"
                        class="h-11 rounded-full border border-black/15 bg-white px-4 text-sm text-[#070607]"
                    >
                        <option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option>
                    </select>
                    <Button variant="ghost" @click="fetchMarketplace" :disabled="loading" class="rounded-full min-h-[44px]">
                        <RefreshCw class="w-4 h-4" :class="{ 'animate-spin': loading }" />
                    </Button>
                </div>
            </div>

            <Alert v-if="actionMessage" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                <AlertTitle>Kasus Diambil</AlertTitle>
                <AlertDescription class="flex flex-wrap items-center justify-between gap-2">
                    <span>{{ actionMessage }}</span>
                    <Button size="sm" variant="outline" @click="router.push('/paralegal')" class="rounded-full">
                        Lihat di Kanban
                    </Button>
                </AlertDescription>
            </Alert>

            <Alert v-if="actionError || error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Terjadi Kendala</AlertTitle>
                <AlertDescription>{{ actionError || error }}</AlertDescription>
            </Alert>

            <div v-if="loading" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div v-for="i in 4" :key="i" class="h-44 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <Card v-else-if="cases.length === 0" class="bg-white border border-black/10 p-12 text-center">
                <Briefcase class="w-10 h-10 mx-auto text-black/25 mb-3" />
                <h2 class="text-lg font-bold text-[#070607]">Belum Ada Kasus Terbuka</h2>
                <p class="text-sm text-black/60 mt-1">
                    Saat ini belum ada kasus baru di marketplace untuk kategori yang dipilih.
                </p>
            </Card>

            <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <Card v-for="item in cases" :key="item.id" class="p-5 bg-white border border-black/10 flex flex-col justify-between gap-4">
                    <div class="space-y-2">
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <Badge variant="outline" class="capitalize text-xs">{{ item.category }}</Badge>
                            <span class="text-xs text-black/45 flex items-center gap-1">
                                <Clock class="w-3.5 h-3.5" />
                                {{ formatDate(item.created_at) }}
                            </span>
                        </div>
                        <h3 class="font-bold text-lg text-[#070607]">{{ item.title }}</h3>
                        <p class="text-sm text-black/65 line-clamp-3">{{ item.description }}</p>
                        <p class="text-xs text-black/50 pt-1">Klien: {{ item.client?.name || 'Klien RCI' }}</p>
                    </div>

                    <Button
                        @click="handleApply(item)"
                        :disabled="applyingId === item.id"
                        class="w-full min-h-[44px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white"
                    >
                        {{ applyingId === item.id ? 'Memproses...' : 'Ambil Kasus Ini' }}
                    </Button>
                </Card>
            </div>
        </div>
    </div>
</template>
