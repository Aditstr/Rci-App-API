<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Card, CardHeader, CardTitle, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { ArrowLeft, Send, AlertCircle, XCircle, Loader2, RefreshCw } from 'lucide-vue-next';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();

const loading = ref(true);
const error = ref(null);
const consultation = ref(null);

const messages = ref([]);
const messagesLoading = ref(false);
const inputMessage = ref('');
const sending = ref(false);
const sendError = ref('');

const cancelling = ref(false);
const cancelError = ref('');

const chatBox = ref(null);
let pollTimer = null;

const statusLabel = (status) => {
    const map = {
        queued: 'Menunggu Paralegal',
        assigned: 'Paralegal Ditugaskan (Belum Dimulai)',
        in_progress: 'Sedang Berlangsung',
        completed: 'Selesai',
        cancelled: 'Dibatalkan',
    };
    return map[status] || status;
};

const canCancel = computed(() => {
    if (!consultation.value) return false;
    return ['queued', 'assigned'].includes(consultation.value.consultation_status) && !consultation.value.consultation_started_at;
});

const canChat = computed(() => {
    if (!consultation.value) return false;
    return ['assigned', 'in_progress'].includes(consultation.value.consultation_status);
});

const scrollToBottom = async () => {
    await nextTick();
    if (chatBox.value) {
        chatBox.value.scrollTop = chatBox.value.scrollHeight;
    }
};

const fetchMessages = async (scroll = false) => {
    if (!consultation.value?.case_id) return;
    try {
        const res = await api.get(`/cases/${consultation.value.case_id}/messages`);
        const payload = res.data?.data ?? [];
        messages.value = Array.isArray(payload) ? payload : (payload.data || []);
        if (scroll) scrollToBottom();

        if (canChat.value) {
            api.put(`/cases/${consultation.value.case_id}/messages/read`).catch(() => {});
        }
    } catch {
        // Keep current messages on transient polling errors.
    }
};

const fetchConsultation = async (initial = false) => {
    if (initial) loading.value = true;
    error.value = null;
    try {
        const res = await api.get(`/rci/consultations/${route.params.publicRef}`);
        consultation.value = res.data?.data || null;

        if (consultation.value?.case_id) {
            if (initial) messagesLoading.value = true;
            await fetchMessages(initial);
            messagesLoading.value = false;
        }
    } catch (err) {
        error.value = err.response?.data?.message || 'Konsultasi tidak ditemukan atau tidak dapat diakses.';
    } finally {
        loading.value = false;
    }
};

const handleSend = async () => {
    const text = inputMessage.value.trim();
    if (!text || sending.value || !consultation.value?.case_id) return;

    sendError.value = '';
    sending.value = true;
    try {
        await api.post(`/cases/${consultation.value.case_id}/messages`, { message: text });
        inputMessage.value = '';
        await fetchConsultation(false);
        scrollToBottom();
    } catch (err) {
        sendError.value = err.response?.data?.message || 'Gagal mengirim pesan.';
    } finally {
        sending.value = false;
    }
};

const handleCancel = async () => {
    if (!confirm('Batalkan permintaan konsultasi ini?')) return;
    cancelError.value = '';
    cancelling.value = true;
    try {
        await api.post(`/rci/consultations/${route.params.publicRef}/cancel`);
        await fetchConsultation(false);
    } catch (err) {
        cancelError.value = err.response?.data?.message || 'Konsultasi tidak dapat dibatalkan.';
    } finally {
        cancelling.value = false;
    }
};

const formatTime = (iso) => {
    if (!iso) return '';
    return new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
};

onMounted(async () => {
    await fetchConsultation(true);
    pollTimer = setInterval(() => {
        if (consultation.value && ['queued', 'assigned', 'in_progress'].includes(consultation.value.consultation_status)) {
            fetchConsultation(false);
        }
    }, 5000);
});

onBeforeUnmount(() => {
    if (pollTimer) clearInterval(pollTimer);
});
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-5xl mx-auto space-y-6">
            <div class="flex items-center justify-between gap-3">
                <Button variant="ghost" @click="router.push('/client/consultations')" class="gap-2 rounded-full min-h-[44px]">
                    <ArrowLeft class="w-4 h-4" />
                    Kembali ke Konsultasi
                </Button>
                <Button variant="outline" @click="fetchConsultation(false)" class="gap-2 rounded-full min-h-[44px]">
                    <RefreshCw class="w-4 h-4" />
                    Segarkan
                </Button>
            </div>

            <div v-if="loading" class="space-y-4">
                <div class="h-32 bg-black/5 rounded-2xl animate-pulse" />
                <div class="h-80 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <Alert v-else-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Tidak Dapat Memuat Konsultasi</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <template v-else-if="consultation">
                <Card class="bg-[#f7f6f2] border border-black/10 p-5 sm:p-6">
                    <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
                        <div class="space-y-2">
                            <div class="flex items-center gap-2 flex-wrap">
                                <Badge variant="outline" class="bg-white">{{ statusLabel(consultation.consultation_status) }}</Badge>
                                <Badge variant="outline" class="bg-white capitalize">{{ consultation.category }}</Badge>
                            </div>
                            <h1 class="font-display text-2xl sm:text-3xl font-bold text-[#070607]">
                                {{ consultation.title }}
                            </h1>
                            <p class="text-sm text-black/70 whitespace-pre-line">{{ consultation.description }}</p>
                        </div>

                        <Button
                            v-if="canCancel"
                            variant="destructive"
                            :disabled="cancelling"
                            @click="handleCancel"
                            class="gap-2 rounded-full min-h-[44px] shrink-0"
                        >
                            <XCircle class="w-4 h-4" />
                            {{ cancelling ? 'Membatalkan...' : 'Batalkan Konsultasi' }}
                        </Button>
                    </div>

                    <Alert v-if="cancelError" variant="destructive" class="mt-4">
                        <AlertCircle class="w-4 h-4" />
                        <AlertDescription>{{ cancelError }}</AlertDescription>
                    </Alert>
                </Card>

                <Card class="bg-white border border-black/10 overflow-hidden">
                    <CardHeader class="border-b border-black/10 py-4">
                        <CardTitle class="text-base font-bold text-[#070607]">Ruang Chat Konsultasi</CardTitle>
                    </CardHeader>
                    <CardContent class="p-0">
                        <div v-if="consultation.consultation_status === 'queued'" class="p-8 text-center text-sm text-black/60">
                            Permintaan Anda sedang dalam antrean. Ruang chat akan aktif begitu paralegal menerima konsultasi ini.
                        </div>

                        <template v-else>
                            <div ref="chatBox" class="h-[420px] overflow-y-auto p-4 sm:p-6 space-y-3 bg-[#fafafa]">
                                <div v-if="messagesLoading" class="flex justify-center py-10">
                                    <Loader2 class="w-6 h-6 animate-spin text-[#fc5000]" />
                                </div>
                                <div v-else-if="messages.length === 0" class="text-center py-12 text-sm text-black/50">
                                    Belum ada pesan. Kirim pesan pertama untuk memulai sesi konsultasi.
                                </div>
                                <div
                                    v-for="msg in messages"
                                    :key="msg.id"
                                    class="flex"
                                    :class="msg.sender?.role === auth.role && msg.sender?.name === auth.userName ? 'justify-end' : 'justify-start'"
                                >
                                    <div
                                        class="max-w-[82%] sm:max-w-[70%] rounded-2xl px-4 py-2.5 text-sm shadow-xs"
                                        :class="msg.sender?.role === auth.role && msg.sender?.name === auth.userName
                                            ? 'bg-[#070607] text-white'
                                            : 'bg-white border border-black/10 text-[#070607]'"
                                    >
                                        <p class="text-[11px] opacity-70 mb-1 font-medium">{{ msg.sender?.name || 'Pengguna' }}</p>
                                        <p class="whitespace-pre-wrap break-words">{{ msg.message }}</p>
                                        <p class="text-[10px] opacity-60 mt-1 text-right">{{ formatTime(msg.created_at) }}</p>
                                    </div>
                                </div>
                            </div>

                            <div v-if="sendError" class="px-4 pt-3">
                                <Alert variant="destructive">
                                    <AlertCircle class="w-4 h-4" />
                                    <AlertDescription>{{ sendError }}</AlertDescription>
                                </Alert>
                            </div>

                            <form v-if="canChat" @submit.prevent="handleSend" class="p-4 border-t border-black/10 bg-white flex items-center gap-2">
                                <Input
                                    v-model="inputMessage"
                                    type="text"
                                    placeholder="Tulis pesan konsultasi Anda..."
                                    maxlength="5000"
                                    class="flex-1 min-h-[44px]"
                                    :disabled="sending"
                                />
                                <Button type="submit" :disabled="sending || !inputMessage.trim()" class="min-h-[44px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white gap-2 px-5">
                                    <Send class="w-4 h-4" />
                                    <span class="hidden sm:inline">Kirim</span>
                                </Button>
                            </form>
                            <div v-else class="p-4 border-t border-black/10 bg-[#f7f6f2] text-center text-xs text-black/60">
                                Sesi konsultasi ini sudah berakhir. Anda hanya dapat membaca riwayat percakapan.
                            </div>
                        </template>
                    </CardContent>
                </Card>
            </template>
        </div>
    </div>
</template>
