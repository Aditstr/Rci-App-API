<script setup>
import { computed, onMounted, ref } from 'vue';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { Plus, Search, RefreshCw, AlertCircle, FileText, MessageSquare, ArrowRight } from 'lucide-vue-next';

const loading = ref(true);
const error = ref(null);
const cases = ref([]);
const search = ref('');
const statusFilter = ref('all');

const statusTabs = [
    { key: 'all', label: 'Semua' },
    { key: 'active', label: 'Berjalan' },
    { key: 'awaiting_confirmation', label: 'Menunggu Konfirmasi' },
    { key: 'completed', label: 'Selesai' },
    { key: 'closed', label: 'Batal / Sengketa' },
];

const statusLabel = (s) => {
    const map = {
        submitted: 'Diajukan',
        pending: 'Menunggu',
        assigned: 'Ditugaskan',
        active: 'Aktif',
        in_progress: 'Diproses',
        reviewing: 'Direview',
        on_hold: 'Ditunda',
        escalated: 'Dieskalasi',
        awaiting_confirmation: 'Menunggu Konfirmasi',
        completed: 'Selesai',
        cancelled: 'Dibatalkan',
        dispute: 'Sengketa',
    };
    return map[s] || s;
};

const filteredCases = computed(() => {
    const q = search.value.trim().toLowerCase();
    return cases.value.filter((c) => {
        const matchesStatus =
            statusFilter.value === 'all' ||
            (statusFilter.value === 'active' && ['submitted', 'pending', 'assigned', 'active', 'in_progress', 'reviewing', 'on_hold', 'escalated'].includes(c.status)) ||
            (statusFilter.value === 'awaiting_confirmation' && c.status === 'awaiting_confirmation') ||
            (statusFilter.value === 'completed' && c.status === 'completed') ||
            (statusFilter.value === 'closed' && ['cancelled', 'dispute'].includes(c.status));

        if (!matchesStatus) return false;
        if (!q) return true;
        return (c.title || '').toLowerCase().includes(q) || (c.case_number || '').toLowerCase().includes(q);
    });
});

const fetchCases = async () => {
    loading.value = true;
    error.value = null;
    try {
        const res = await api.get('/cases');
        const payload = res.data?.data;
        cases.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat daftar kasus.';
    } finally {
        loading.value = false;
    }
};

onMounted(fetchCases);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-6xl mx-auto space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <div>
                    <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                        Kasus Hukum
                    </Badge>
                    <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                        DAFTAR KASUS SAYA
                    </h1>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <router-link to="/client/cases/create">
                        <Button class="gap-2 rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px]">
                            <Plus class="w-4 h-4" />
                            Ajukan Kasus Baru
                        </Button>
                    </router-link>
                    <Button variant="ghost" @click="fetchCases" :disabled="loading" class="rounded-full min-h-[44px]">
                        <RefreshCw class="w-4 h-4" :class="{ 'animate-spin': loading }" />
                    </Button>
                </div>
            </div>

            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="tab in statusTabs"
                        :key="tab.key"
                        size="sm"
                        :variant="statusFilter === tab.key ? 'default' : 'outline'"
                        @click="statusFilter = tab.key"
                        class="rounded-full min-h-[38px]"
                    >
                        {{ tab.label }}
                    </Button>
                </div>

                <div class="relative w-full sm:w-64">
                    <Search class="w-4 h-4 text-black/40 absolute left-3 top-1/2 -translate-y-1/2" />
                    <Input v-model="search" type="search" placeholder="Cari judul / no. kasus..." class="pl-9 bg-white" />
                </div>
            </div>

            <Alert v-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Gagal Memuat Kasus</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <div v-if="loading" class="space-y-3">
                <div v-for="i in 3" :key="i" class="h-24 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <Card v-else-if="filteredCases.length === 0" class="bg-white border border-black/10 p-12 text-center">
                <FileText class="w-10 h-10 mx-auto text-black/25 mb-3" />
                <h2 class="text-lg font-bold text-[#070607]">Belum Ada Kasus</h2>
                <p class="text-sm text-black/60 mt-1">
                    Tidak ada kasus yang cocok dengan filter saat ini.
                </p>
            </Card>

            <div v-else class="space-y-3">
                <Card
                    v-for="c in filteredCases"
                    :key="c.id"
                    class="p-5 bg-white border border-black/10 flex flex-col sm:flex-row sm:items-center justify-between gap-4"
                >
                    <div class="space-y-1 min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-xs font-mono text-black/50">{{ c.case_number }}</span>
                            <Badge variant="outline" class="text-xs">{{ statusLabel(c.status) }}</Badge>
                        </div>
                        <h3 class="font-bold text-base sm:text-lg text-[#070607] truncate">{{ c.title }}</h3>
                        <p class="text-xs text-black/60">
                            Pakar: {{ c.expert?.name || 'Menunggu penugasan' }}
                        </p>
                    </div>

                    <div class="flex items-center gap-2 shrink-0">
                        <router-link v-if="c.expert_id" :to="`/client/cases/${c.id}/chat`">
                            <Button variant="outline" size="sm" class="gap-1.5 rounded-full min-h-[40px]">
                                <MessageSquare class="w-4 h-4" />
                                Chat
                            </Button>
                        </router-link>
                        <router-link :to="`/client/cases/${c.id}`">
                            <Button size="sm" class="gap-1.5 rounded-full bg-[#070607] hover:bg-black/80 text-white min-h-[40px]">
                                Detail
                                <ArrowRight class="w-4 h-4" />
                            </Button>
                        </router-link>
                    </div>
                </Card>
            </div>
        </div>
    </div>
</template>
