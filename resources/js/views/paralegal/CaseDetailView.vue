<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import api from '@/services/api';
import { isPreviewableDocument, openCaseDocument } from '@/utils/case-document';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Card, CardHeader, CardTitle, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { ArrowLeft, Send, Upload, CheckCircle2, ArrowUpRight, AlertCircle, FileText, Loader2, RefreshCw, Eye, Download } from 'lucide-vue-next';

const route = useRoute();
const router = useRouter();
const auth = useAuthStore();

const loading = ref(true);
const error = ref('');
const caseData = ref(null);
const actionMsg = ref('');
const actionErr = ref('');

const messages = ref([]);
const inputMessage = ref('');
const sending = ref(false);
const sendErr = ref('');
const chatBox = ref(null);
let pollTimer = null;

const docFile = ref(null);
const docKey = ref(0);
const uploadingDoc = ref(false);
const openingDocId = ref(null);

const completionNotes = ref('');
const showCompleteForm = ref(false);
const completing = ref(false);

const showEscalateForm = ref(false);
const lawyers = ref([]);
const selectedLawyerId = ref('');
const escalating = ref(false);

const updatingStatus = ref(false);

const editableStatuses = ['assigned', 'active', 'in_progress', 'reviewing', 'on_hold'];
const completableStatuses = ['in_progress', 'reviewing', 'escalated', 'active'];

const isParalegal = computed(() => auth.role === 'paralegal');
const isClosed = computed(() => ['completed', 'cancelled'].includes(caseData.value?.status || ''));
const canUpdateStatus = computed(() => isParalegal.value && editableStatuses.includes(caseData.value?.status || ''));
const canEscalate = computed(() => isParalegal.value && editableStatuses.includes(caseData.value?.status || ''));
const canComplete = computed(() => completableStatuses.includes(caseData.value?.status || ''));

const backPath = computed(() => (auth.role === 'lawyer' ? '/lawyer' : '/paralegal'));

const scrollToBottom = async () => {
    await nextTick();
    if (chatBox.value) chatBox.value.scrollTop = chatBox.value.scrollHeight;
};

const fetchMessages = async (scroll = false) => {
    try {
        const res = await api.get(`/expert/cases/${route.params.id}/messages`);
        const payload = res.data?.data ?? [];
        messages.value = Array.isArray(payload) ? payload : (payload.data || []);
        if (scroll) scrollToBottom();
        if (!isClosed.value) {
            api.put(`/expert/cases/${route.params.id}/messages/read`).catch(() => {});
        }
    } catch {
        // Keep current messages on transient poll errors.
    }
};

const fetchCase = async (initial = false) => {
    if (initial) loading.value = true;
    error.value = '';
    try {
        const res = await api.get(`/expert/cases/${route.params.id}`);
        caseData.value = res.data?.data || res.data;
        await fetchMessages(initial);
    } catch (err) {
        error.value = err.response?.data?.message || 'Kasus tidak ditemukan atau tidak dapat diakses.';
    } finally {
        loading.value = false;
    }
};

const handleUpdateStatus = async (newStatus) => {
    actionMsg.value = '';
    actionErr.value = '';
    updatingStatus.value = true;
    try {
        await api.post(`/paralegal/cases/${route.params.id}/status`, { status: newStatus });
        actionMsg.value = `Status kasus diperbarui menjadi ${newStatus}.`;
        await fetchCase(false);
    } catch (err) {
        actionErr.value = err.response?.data?.message || 'Gagal memperbarui status kasus.';
    } finally {
        updatingStatus.value = false;
    }
};

const openEscalate = async () => {
    showEscalateForm.value = !showEscalateForm.value;
    if (showEscalateForm.value && lawyers.value.length === 0) {
        try {
            const res = await api.get('/paralegal/lawyers');
            lawyers.value = res.data?.data || [];
        } catch {
            actionErr.value = 'Gagal memuat daftar advokat terverifikasi.';
        }
    }
};

const handleEscalate = async () => {
    if (!selectedLawyerId.value) return;
    actionMsg.value = '';
    actionErr.value = '';
    escalating.value = true;
    try {
        await api.post(`/paralegal/cases/${route.params.id}/escalate`, {
            lawyer_id: Number(selectedLawyerId.value),
        });
        router.push('/paralegal');
    } catch (err) {
        actionErr.value = err.response?.data?.message || 'Gagal mengekskalasi kasus.';
    } finally {
        escalating.value = false;
    }
};

const handleComplete = async () => {
    if (!completionNotes.value.trim()) return;
    actionMsg.value = '';
    actionErr.value = '';
    completing.value = true;
    try {
        await api.post(`/expert/cases/${route.params.id}/complete`, {
            completion_notes: completionNotes.value.trim(),
        });
        showCompleteForm.value = false;
        completionNotes.value = '';
        actionMsg.value = 'Kasus ditandai selesai dan menunggu konfirmasi klien.';
        await fetchCase(false);
    } catch (err) {
        actionErr.value = err.response?.data?.message || 'Gagal menandai kasus selesai.';
    } finally {
        completing.value = false;
    }
};

const handleOpenDocument = async (doc, preview = false) => {
    if (openingDocId.value) return;
    actionErr.value = '';
    openingDocId.value = doc.id;
    try {
        await openCaseDocument(api, `/expert/cases/${route.params.id}/documents/${doc.id}`, doc, { preview });
    } catch (err) {
        actionErr.value = err.response?.data?.message || 'Gagal membuka dokumen kasus.';
    } finally {
        openingDocId.value = null;
    }
};

const handleUploadDocument = async () => {
    if (!docFile.value) return;
    actionMsg.value = '';
    actionErr.value = '';
    uploadingDoc.value = true;
    try {
        const fd = new FormData();
        fd.append('file', docFile.value);
        fd.append('document_type', 'other');
        await api.post(`/expert/cases/${route.params.id}/documents`, fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        docFile.value = null;
        docKey.value += 1;
        actionMsg.value = 'Dokumen berhasil diunggah.';
        await fetchCase(false);
    } catch (err) {
        actionErr.value = err.response?.data?.message || 'Gagal mengunggah dokumen.';
    } finally {
        uploadingDoc.value = false;
    }
};

const handleSend = async () => {
    const text = inputMessage.value.trim();
    if (!text || sending.value) return;
    sendErr.value = '';
    sending.value = true;
    try {
        await api.post(`/expert/cases/${route.params.id}/messages`, { message: text });
        inputMessage.value = '';
        await fetchMessages(true);
    } catch (err) {
        sendErr.value = err.response?.data?.message || 'Gagal mengirim pesan.';
    } finally {
        sending.value = false;
    }
};

const formatTime = (iso) => (iso ? new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }) : '');

onMounted(async () => {
    await fetchCase(true);
    pollTimer = setInterval(() => fetchMessages(false), 5000);
});

onBeforeUnmount(() => {
    if (pollTimer) clearInterval(pollTimer);
});
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-6xl mx-auto space-y-6">
            <div class="flex items-center justify-between gap-3">
                <Button variant="ghost" @click="router.push(backPath)" class="gap-2 rounded-full min-h-[44px]">
                    <ArrowLeft class="w-4 h-4" />
                    Kembali
                </Button>
                <Button variant="outline" @click="fetchCase(false)" class="gap-2 rounded-full min-h-[44px]">
                    <RefreshCw class="w-4 h-4" />
                    Segarkan
                </Button>
            </div>

            <div v-if="loading" class="h-64 bg-black/5 rounded-2xl animate-pulse" />

            <Alert v-else-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Gagal Memuat Kasus</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <template v-else-if="caseData">
                <Alert v-if="actionMsg" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                    <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                    <AlertDescription>{{ actionMsg }}</AlertDescription>
                </Alert>

                <Alert v-if="actionErr" variant="destructive">
                    <AlertCircle class="w-4 h-4" />
                    <AlertDescription>{{ actionErr }}</AlertDescription>
                </Alert>

                <Card class="bg-[#f7f6f2] border border-black/10 p-5 sm:p-6 space-y-4">
                    <div class="flex flex-col lg:flex-row lg:items-start justify-between gap-4">
                        <div class="space-y-1.5">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="text-xs font-mono text-black/50">{{ caseData.case_number }}</span>
                                <Badge variant="outline" class="bg-white">{{ caseData.status }}</Badge>
                                <Badge variant="outline" class="bg-white capitalize">{{ caseData.category }}</Badge>
                            </div>
                            <h1 class="font-display text-2xl sm:text-3xl font-bold text-[#070607]">{{ caseData.title }}</h1>
                            <p class="text-sm text-black/70 whitespace-pre-line">{{ caseData.description }}</p>
                            <p class="text-xs text-black/55">Klien: {{ caseData.client?.name || '-' }}</p>
                        </div>

                        <div class="flex flex-wrap items-center gap-2 shrink-0">
                            <Button v-if="canUpdateStatus" size="sm" variant="outline" :disabled="updatingStatus" @click="handleUpdateStatus('in_progress')" class="rounded-full min-h-[40px]">
                                Diproses
                            </Button>
                            <Button v-if="canUpdateStatus" size="sm" variant="outline" :disabled="updatingStatus" @click="handleUpdateStatus('reviewing')" class="rounded-full min-h-[40px]">
                                Direview
                            </Button>
                            <Button v-if="canUpdateStatus" size="sm" variant="outline" :disabled="updatingStatus" @click="handleUpdateStatus('on_hold')" class="rounded-full min-h-[40px]">
                                Tunda
                            </Button>
                            <Button v-if="canEscalate" size="sm" variant="outline" @click="openEscalate" class="gap-1.5 rounded-full min-h-[40px] border-black/25">
                                <ArrowUpRight class="w-4 h-4" />
                                Eskalasi Advokat
                            </Button>
                            <Button v-if="canComplete" size="sm" @click="showCompleteForm = !showCompleteForm" class="gap-1.5 rounded-full bg-emerald-600 hover:bg-emerald-700 text-white min-h-[40px]">
                                <CheckCircle2 class="w-4 h-4" />
                                Tandai Selesai
                            </Button>
                        </div>
                    </div>

                    <div v-if="showEscalateForm" class="p-4 rounded-xl bg-white border border-black/10 space-y-3">
                        <p class="text-sm font-semibold text-[#070607]">Pilih Advokat Terverifikasi</p>
                        <div class="flex flex-col sm:flex-row gap-2">
                            <select v-model="selectedLawyerId" class="h-11 flex-1 rounded-lg border border-black/15 bg-white px-3 text-sm">
                                <option value="">-- Pilih Advokat --</option>
                                <option v-for="l in lawyers" :key="l.id" :value="l.id">
                                    {{ l.name }} ({{ l.experience_years }} thn)
                                </option>
                            </select>
                            <Button :disabled="!selectedLawyerId || escalating" @click="handleEscalate" class="rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px] px-5">
                                {{ escalating ? 'Mengekskalasi...' : 'Kirim Eskalasi' }}
                            </Button>
                        </div>
                    </div>

                    <div v-if="showCompleteForm" class="p-4 rounded-xl bg-white border border-black/10 space-y-3">
                        <p class="text-sm font-semibold text-[#070607]">Catatan Penyelesaian Kasus (Wajib)</p>
                        <Textarea v-model="completionNotes" rows="3" placeholder="Ringkasan hasil penanganan kasus untuk klien..." />
                        <div class="flex justify-end gap-2">
                            <Button variant="outline" size="sm" @click="showCompleteForm = false" class="rounded-full">Batal</Button>
                            <Button size="sm" :disabled="!completionNotes.trim() || completing" @click="handleComplete" class="rounded-full bg-emerald-600 hover:bg-emerald-700 text-white">
                                {{ completing ? 'Menyimpan...' : 'Kirim Penyelesaian' }}
                            </Button>
                        </div>
                    </div>
                </Card>

                <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 items-start">
                    <Card class="lg:col-span-4 bg-white border border-black/10">
                        <CardHeader>
                            <CardTitle class="text-base font-bold text-[#070607]">Dokumen Kasus</CardTitle>
                        </CardHeader>
                        <CardContent class="space-y-4">
                            <div v-if="!caseData.documents?.length" class="text-xs text-black/50">
                                Belum ada dokumen pada kasus ini.
                            </div>
                            <ul v-else class="space-y-2">
                                <li v-for="doc in caseData.documents" :key="doc.id" class="flex items-center justify-between gap-2 text-xs text-[#070607] p-2.5 rounded-lg bg-[#f7f6f2]">
                                    <div class="flex items-center gap-2 min-w-0">
                                        <FileText class="w-4 h-4 text-[#fc5000] shrink-0" />
                                        <span class="truncate font-medium" :title="doc.file_name">{{ doc.file_name }}</span>
                                    </div>
                                    <div class="flex items-center gap-1 shrink-0">
                                        <Button
                                            v-if="isPreviewableDocument(doc)"
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            :disabled="openingDocId === doc.id"
                                            @click="handleOpenDocument(doc, true)"
                                            title="Lihat dokumen"
                                            class="h-8 px-2 text-xs text-[#fc5000] hover:bg-orange-50"
                                        >
                                            <Loader2 v-if="openingDocId === doc.id" class="w-3.5 h-3.5 animate-spin" />
                                            <Eye v-else class="w-3.5 h-3.5" />
                                            <span class="ml-1">Lihat</span>
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            :disabled="openingDocId === doc.id"
                                            @click="handleOpenDocument(doc, false)"
                                            title="Unduh dokumen"
                                            class="h-8 px-2 text-xs text-black/70 hover:bg-black/5"
                                        >
                                            <Download class="w-3.5 h-3.5" />
                                        </Button>
                                    </div>
                                </li>
                            </ul>

                            <div v-if="!isClosed" class="pt-3 border-t border-black/10 space-y-2">
                                <input
                                    :key="docKey"
                                    type="file"
                                    @change="(e) => { docFile = e.target.files?.[0] || null; }"
                                    class="block w-full text-xs text-black/70 border border-black/15 rounded-lg p-1.5"
                                />
                                <Button size="sm" variant="outline" :disabled="!docFile || uploadingDoc" @click="handleUploadDocument" class="w-full gap-1.5 rounded-full min-h-[40px]">
                                    <Upload class="w-4 h-4" />
                                    {{ uploadingDoc ? 'Mengunggah...' : 'Unggah Dokumen' }}
                                </Button>
                            </div>
                            <p v-else class="pt-3 border-t border-black/10 text-xs text-black/50">
                                Unggah dokumen ditutup karena kasus sudah {{ caseData.status === 'cancelled' ? 'dibatalkan' : 'selesai' }}.
                            </p>
                        </CardContent>
                    </Card>

                    <Card class="lg:col-span-8 bg-white border border-black/10 overflow-hidden">
                        <CardHeader class="border-b border-black/10 py-4">
                            <CardTitle class="text-base font-bold text-[#070607]">Chat Kasus</CardTitle>
                        </CardHeader>
                        <CardContent class="p-0">
                            <div ref="chatBox" class="h-[400px] overflow-y-auto p-4 sm:p-5 space-y-3 bg-[#fafafa]">
                                <div v-if="messages.length === 0" class="text-center py-12 text-sm text-black/50">
                                    Belum ada percakapan pada kasus ini.
                                </div>
                                <div
                                    v-for="msg in messages"
                                    :key="msg.id"
                                    class="flex"
                                    :class="msg.sender_id === auth.user?.id ? 'justify-end' : 'justify-start'"
                                >
                                    <div
                                        class="max-w-[82%] sm:max-w-[70%] rounded-2xl px-4 py-2.5 text-sm"
                                        :class="msg.sender_id === auth.user?.id ? 'bg-[#070607] text-white' : 'bg-white border border-black/10 text-[#070607]'"
                                    >
                                        <p class="text-[11px] opacity-70 mb-1 font-medium">{{ msg.sender?.name || 'Pengguna' }}</p>
                                        <p class="whitespace-pre-wrap break-words">{{ msg.message }}</p>
                                        <p class="text-[10px] opacity-60 mt-1 text-right">{{ formatTime(msg.created_at) }}</p>
                                    </div>
                                </div>
                            </div>

                            <div v-if="sendErr" class="px-4 pt-3">
                                <Alert variant="destructive">
                                    <AlertCircle class="w-4 h-4" />
                                    <AlertDescription>{{ sendErr }}</AlertDescription>
                                </Alert>
                            </div>

                            <form v-if="!isClosed" @submit.prevent="handleSend" class="p-4 border-t border-black/10 bg-white flex items-center gap-2">
                                <Input
                                    v-model="inputMessage"
                                    type="text"
                                    placeholder="Tulis pesan untuk klien..."
                                    maxlength="5000"
                                    class="flex-1 min-h-[44px]"
                                    :disabled="sending"
                                />
                                <Button type="submit" :disabled="sending || !inputMessage.trim()" class="min-h-[44px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white gap-2 px-5">
                                    <Loader2 v-if="sending" class="w-4 h-4 animate-spin" />
                                    <Send v-else class="w-4 h-4" />
                                    <span class="hidden sm:inline">Kirim</span>
                                </Button>
                            </form>
                            <div v-else class="p-4 border-t border-black/10 bg-[#f7f6f2] text-center text-xs text-black/60">
                                Kasus ini telah {{ caseData.status === 'cancelled' ? 'dibatalkan' : 'selesai' }}. Riwayat percakapan hanya dapat dibaca.
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </template>
        </div>
    </div>
</template>
