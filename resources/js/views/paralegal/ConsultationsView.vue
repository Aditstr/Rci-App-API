<script setup>
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { MessageSquare, RefreshCw, AlertCircle, Clock, ArrowRight } from 'lucide-vue-next';

const router = useRouter();

const activeTab = ref('queue');
const loading = ref(true);
const error = ref('');
const actionError = ref('');
const items = ref([]);
const acceptingRef = ref(null);

const tabs = [
    { key: 'queue', label: 'Antrean Masuk' },
    { key: 'active', label: 'Sedang Ditangani' },
    { key: 'completed', label: 'Selesai' },
];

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

const fetchTab = async () => {
    loading.value = true;
    error.value = '';
    actionError.value = '';
    try {
        const endpoint =
            activeTab.value === 'queue'
                ? '/paralegal/consultations/queue'
                : `/paralegal/consultations?filter=${activeTab.value}`;
        const res = await api.get(endpoint);
        const payload = res.data?.data;
        items.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat daftar konsultasi.';
    } finally {
        loading.value = false;
    }
};

const switchTab = (key) => {
    activeTab.value = key;
    fetchTab();
};

const handleAccept = async (item) => {
    actionError.value = '';
    acceptingRef.value = item.public_ref;
    try {
        await api.post(`/paralegal/consultations/queue/${item.public_ref}/accept`);
        router.push(`/paralegal/consultations/${item.public_ref}`);
    } catch (err) {
        actionError.value = err.response?.data?.message || 'Konsultasi tidak dapat diterima (mungkin sudah diambil atau membership klien berakhir).';
        await fetchTab();
    } finally {
        acceptingRef.value = null;
    }
};

onMounted(fetchTab);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-6xl mx-auto space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <div>
                    <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                        Konsultasi Membership
                    </Badge>
                    <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                        ANTREAN &amp; RIWAYAT KONSULTASI
                    </h1>
                    <p class="text-sm text-black/60 mt-1">
                        Ambil permintaan konsultasi dari antrean (terlama lebih dulu) dan layani klien melalui ruang chat.
                    </p>
                </div>

                <Button variant="ghost" @click="fetchTab" :disabled="loading" class="gap-2 rounded-full min-h-[44px] self-start sm:self-center">
                    <RefreshCw class="w-4 h-4" :class="{ 'animate-spin': loading }" />
                    Muat Ulang
                </Button>
            </div>

            <div class="flex flex-wrap gap-2">
                <Button
                    v-for="t in tabs"
                    :key="t.key"
                    size="sm"
                    :variant="activeTab === t.key ? 'default' : 'outline'"
                    @click="switchTab(t.key)"
                    class="rounded-full min-h-[40px] px-4"
                >
                    {{ t.label }}
                </Button>
            </div>

            <Alert v-if="error || actionError" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Terjadi Kendala</AlertTitle>
                <AlertDescription>{{ actionError || error }}</AlertDescription>
            </Alert>

            <div v-if="loading" class="space-y-3">
                <div v-for="i in 3" :key="i" class="h-24 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <Card v-else-if="items.length === 0" class="bg-white border border-black/10 p-12 text-center">
                <MessageSquare class="w-10 h-10 mx-auto text-black/25 mb-3" />
                <h2 class="text-lg font-bold text-[#070607]">Belum Ada Data</h2>
                <p class="text-sm text-black/60 mt-1">
                    {{ activeTab === 'queue' ? 'Antrean konsultasi sedang kosong.' : 'Belum ada konsultasi pada kategori ini.' }}
                </p>
            </Card>

            <div v-else class="space-y-3">
                <Card
                    v-for="item in items"
                    :key="item.public_ref || item.id"
                    class="p-5 bg-white border border-black/10 flex flex-col sm:flex-row sm:items-center justify-between gap-4"
                >
                    <div class="space-y-1.5 min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <Badge variant="outline" class="capitalize text-xs">{{ item.category || item.case?.category || 'umum' }}</Badge>
                            <Badge v-if="item.consultation_status" variant="outline" class="text-xs">
                                {{ item.consultation_status }}
                            </Badge>
                        </div>
                        <h3 class="font-bold text-base sm:text-lg text-[#070607] truncate">
                            {{ item.title || item.case?.title || 'Konsultasi Hukum' }}
                        </h3>
                        <p v-if="item.description" class="text-sm text-black/60 line-clamp-2">{{ item.description }}</p>
                        <p class="text-xs text-black/45 flex items-center gap-1.5">
                            <Clock class="w-3.5 h-3.5" />
                            {{ formatDate(item.assigned_at || item.created_at) }}
                        </p>
                    </div>

                    <div class="shrink-0">
                        <Button
                            v-if="activeTab === 'queue'"
                            @click="handleAccept(item)"
                            :disabled="acceptingRef === item.public_ref"
                            class="rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px] px-5"
                        >
                            {{ acceptingRef === item.public_ref ? 'Menerima...' : 'Terima Konsultasi' }}
                        </Button>
                        <router-link v-else :to="`/paralegal/consultations/${item.public_ref}`">
                            <Button variant="outline" class="gap-1.5 rounded-full min-h-[44px] px-5">
                                Buka Chat
                                <ArrowRight class="w-4 h-4" />
                            </Button>
                        </router-link>
                    </div>
                </Card>
            </div>
        </div>
    </div>
</template>
