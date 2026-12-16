<script setup>
import { onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { Bell, CheckCheck, RefreshCw, AlertCircle, Clock } from 'lucide-vue-next';

const router = useRouter();
const auth = useAuthStore();

const loading = ref(true);
const error = ref(null);
const notifications = ref([]);
const onlyUnread = ref(false);
const markingAll = ref(false);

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

const fetchNotifications = async () => {
    loading.value = true;
    error.value = null;
    try {
        const params = onlyUnread.value ? { unread: 1 } : {};
        const res = await api.get('/notifications', { params });
        const payload = res.data?.data;
        notifications.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat notifikasi.';
    } finally {
        loading.value = false;
    }
};

const markAllAsRead = async () => {
    markingAll.value = true;
    try {
        await api.post('/notifications/read-all');
        await fetchNotifications();
        window.dispatchEvent(new CustomEvent('rci:notifications-updated'));
    } catch {
        error.value = 'Gagal menandai semua notifikasi sebagai dibaca.';
    } finally {
        markingAll.value = false;
    }
};

const openNotification = async (item) => {
    if (!item.read_at) {
        try {
            await api.post(`/notifications/${item.id}/read`);
            item.read_at = new Date().toISOString();
            window.dispatchEvent(new CustomEvent('rci:notifications-updated'));
        } catch {
            // Continue navigation even if marking read fails transiently.
        }
    }

    const caseId = item.data?.case_id || item.case_id;
    if (caseId) {
        const prefix = auth.role === 'paralegal' ? '/paralegal' : auth.role === 'lawyer' ? '/lawyer' : '/client';
        router.push(`${prefix}/cases/${caseId}`);
    }
};

onMounted(fetchNotifications);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-4xl mx-auto space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <div>
                    <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                        Pusat Pemberitahuan
                    </Badge>
                    <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                        NOTIFIKASI
                    </h1>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <Button
                        variant="outline"
                        @click="markAllAsRead"
                        :disabled="markingAll || notifications.length === 0"
                        class="gap-2 rounded-full border-black/20 min-h-[44px]"
                    >
                        <CheckCheck class="w-4 h-4" />
                        Tandai Semua Dibaca
                    </Button>
                    <Button variant="ghost" @click="fetchNotifications" :disabled="loading" class="gap-2 rounded-full min-h-[44px]">
                        <RefreshCw class="w-4 h-4" :class="{ 'animate-spin': loading }" />
                    </Button>
                </div>
            </div>

            <div class="flex items-center gap-2">
                <Button
                    size="sm"
                    :variant="!onlyUnread ? 'default' : 'outline'"
                    @click="onlyUnread = false; fetchNotifications()"
                    class="rounded-full min-h-[40px] px-4"
                >
                    Semua
                </Button>
                <Button
                    size="sm"
                    :variant="onlyUnread ? 'default' : 'outline'"
                    @click="onlyUnread = true; fetchNotifications()"
                    class="rounded-full min-h-[40px] px-4"
                >
                    Belum Dibaca
                </Button>
            </div>

            <Alert v-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Gagal Memuat</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <div v-if="loading" class="space-y-3">
                <div v-for="i in 4" :key="i" class="h-20 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <Card v-else-if="notifications.length === 0" class="bg-white border border-black/10 p-12 text-center">
                <Bell class="w-10 h-10 mx-auto text-black/25 mb-3" />
                <h2 class="text-lg font-bold text-[#070607]">Tidak Ada Notifikasi</h2>
                <p class="text-sm text-black/60 mt-1">
                    {{ onlyUnread ? 'Semua notifikasi sudah Anda baca.' : 'Pemberitahuan pembaruan kasus dan pembayaran akan muncul di sini.' }}
                </p>
            </Card>

            <div v-else class="space-y-3">
                <button
                    v-for="item in notifications"
                    :key="item.id"
                    type="button"
                    @click="openNotification(item)"
                    class="w-full text-left block rounded-2xl border p-4 sm:p-5 transition-colors cursor-pointer"
                    :class="item.read_at
                        ? 'bg-white border-black/10 hover:border-black/25'
                        : 'bg-orange-50/60 border-orange-200 hover:border-[#fc5000]'"
                >
                    <div class="flex items-start justify-between gap-3">
                        <div class="space-y-1 min-w-0">
                            <p class="text-sm font-medium text-[#070607] break-words">
                                {{ item.message || item.data?.message || 'Pembaruan sistem RCI' }}
                            </p>
                            <p class="text-xs text-black/50 flex items-center gap-1.5">
                                <Clock class="w-3.5 h-3.5" />
                                {{ formatDate(item.created_at) }}
                            </p>
                        </div>
                        <span v-if="!item.read_at" class="h-2.5 w-2.5 rounded-full bg-[#fc5000] shrink-0 mt-1.5" aria-label="Belum dibaca" />
                    </div>
                </button>
            </div>
        </div>
    </div>
</template>
