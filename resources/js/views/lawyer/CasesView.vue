<script setup>
import { onMounted, ref } from 'vue';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { RefreshCw, AlertCircle, FileText, ArrowRight } from 'lucide-vue-next';

const loading = ref(true);
const error = ref('');
const cases = ref([]);

const fetchCases = async () => {
    loading.value = true;
    error.value = '';
    try {
        const res = await api.get('/expert/cases');
        const payload = res.data?.data;
        cases.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat daftar kasus advokat.';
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
                        Kasus Advokat
                    </Badge>
                    <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                        KASUS ESKALASI &amp; PENANGANAN
                    </h1>
                </div>
                <Button variant="ghost" @click="fetchCases" :disabled="loading" class="rounded-full min-h-[44px] self-start sm:self-center">
                    <RefreshCw class="w-4 h-4" :class="{ 'animate-spin': loading }" />
                </Button>
            </div>

            <Alert v-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Gagal Memuat</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <div v-if="loading" class="space-y-3">
                <div v-for="i in 3" :key="i" class="h-24 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <Card v-else-if="cases.length === 0" class="bg-white border border-black/10 p-12 text-center">
                <FileText class="w-10 h-10 mx-auto text-black/25 mb-3" />
                <h2 class="text-lg font-bold text-[#070607]">Belum Ada Kasus</h2>
                <p class="text-sm text-black/60 mt-1">Kasus yang dieskalasi oleh paralegal akan tampil di sini.</p>
            </Card>

            <div v-else class="space-y-3">
                <Card v-for="c in cases" :key="c.id" class="p-5 bg-white border border-black/10 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="space-y-1 min-w-0">
                        <div class="flex items-center gap-2 flex-wrap">
                            <span class="text-xs font-mono text-black/50">{{ c.case_number }}</span>
                            <Badge variant="outline" class="text-xs">{{ c.status }}</Badge>
                        </div>
                        <h3 class="font-bold text-base sm:text-lg text-[#070607] truncate">{{ c.title }}</h3>
                        <p class="text-xs text-black/60">Klien: {{ c.client?.name || '-' }}</p>
                    </div>
                    <router-link :to="`/lawyer/cases/${c.id}`" class="shrink-0">
                        <Button size="sm" class="gap-1.5 rounded-full bg-[#070607] hover:bg-black/80 text-white min-h-[40px]">
                            Buka Detail &amp; Chat
                            <ArrowRight class="w-4 h-4" />
                        </Button>
                    </router-link>
                </Card>
            </div>
        </div>
    </div>
</template>
