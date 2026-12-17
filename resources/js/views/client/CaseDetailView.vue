<script setup>
import { ref, computed, onMounted } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import api from '@/services/api';
import { isPreviewableDocument, openCaseDocument } from '@/utils/case-document';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Textarea } from '@/components/ui/textarea';
import {
    ArrowLeft,
    MessageSquare,
    FileText,
    Calendar,
    User,
    Clock,
    CheckCircle2,
    XCircle,
    AlertTriangle,
    Loader2,
    Scale,
    Upload,
    ChevronRight,
    DollarSign,
    ShieldCheck,
    Hash,
    Tag,
    CircleDot,
    Ban,
    Star,
    Eye,
    Download
} from 'lucide-vue-next';

const router = useRouter();
const route = useRoute();

const caseData = ref(null);
const loading = ref(true);
const error = ref(null);
const actionLoading = ref(null); // 'approve' | 'reject' | 'cancel' | 'confirm' | 'dispute'
const actionError = ref(null);
const actionSuccess = ref(null);
const showDisputeForm = ref(false);
const disputeReason = ref('');

const docFile = ref(null);
const docType = ref('evidence');
const docKey = ref(0);
const uploadingDoc = ref(false);
const openingDocId = ref(null);

const reviewRating = ref(5);
const reviewComment = ref('');
const submittingReview = ref(false);

const docTypes = [
    { value: 'evidence', label: 'Bukti / Lampiran' },
    { value: 'contract', label: 'Kontrak / Perjanjian' },
    { value: 'legal_letter', label: 'Surat Hukum / Somasi' },
    { value: 'identification', label: 'Identitas' },
    { value: 'other', label: 'Lainnya' },
];

const statusConfig = {
    submitted: { label: 'Diajukan', color: 'bg-blue-100 text-blue-700', step: 1 },
    pending: { label: 'Menunggu', color: 'bg-blue-100 text-blue-700', step: 1 },
    assigned: { label: 'Ditugaskan', color: 'bg-indigo-100 text-indigo-700', step: 2 },
    active: { label: 'Aktif', color: 'bg-amber-100 text-amber-700', step: 3 },
    in_progress: { label: 'Dalam Proses', color: 'bg-amber-100 text-amber-700', step: 3 },
    reviewing: { label: 'Direview', color: 'bg-amber-100 text-amber-700', step: 3 },
    on_hold: { label: 'Ditunda', color: 'bg-slate-200 text-slate-700', step: 3 },
    escalated: { label: 'Dieskalasi ke Advokat', color: 'bg-orange-100 text-orange-700', step: 3 },
    awaiting_confirmation: { label: 'Menunggu Konfirmasi', color: 'bg-teal-100 text-teal-700', step: 4 },
    completed: { label: 'Selesai', color: 'bg-emerald-100 text-emerald-700', step: 5 },
    cancelled: { label: 'Dibatalkan', color: 'bg-red-100 text-red-700', step: -1 },
    dispute: { label: 'Sengketa', color: 'bg-red-100 text-red-700', step: -1 },
};

const timelineSteps = [
    { key: 'submitted', label: 'Diajukan', icon: FileText },
    { key: 'assigned', label: 'Ditugaskan', icon: User },
    { key: 'in_progress', label: 'Dalam Proses', icon: Clock },
    { key: 'awaiting_confirmation', label: 'Selesai Expert', icon: CheckCircle2 },
    { key: 'completed', label: 'Selesai', icon: ShieldCheck },
];

const expertSpecializations = computed(() => {
    const tags = caseData.value?.expert?.expert_profile?.specialization_tags;
    if (Array.isArray(tags)) return tags.filter(Boolean).join(', ');
    return typeof tags === 'string' ? tags : '';
});

const currentStep = computed(() => {
    if (!caseData.value) return 0;
    const conf = statusConfig[caseData.value.status];
    return conf ? conf.step : 0;
});

const statusBadge = computed(() => {
    if (!caseData.value) return { label: '-', color: '' };
    return statusConfig[caseData.value.status] || { label: caseData.value.status, color: 'bg-slate-100 text-slate-700' };
});

const formatDate = (dateStr) => {
    if (!dateStr) return '-';
    return new Date(dateStr).toLocaleDateString('id-ID', {
        day: 'numeric', month: 'long', year: 'numeric',
        hour: '2-digit', minute: '2-digit',
    });
};

const formatCurrency = (val) => {
    return new Intl.NumberFormat('id-ID', {
        style: 'currency', currency: 'IDR', maximumFractionDigits: 0,
    }).format(val || 0);
};

const fetchCase = async () => {
    loading.value = true;
    error.value = null;
    try {
        const res = await api.get(`/cases/${route.params.id}`);
        caseData.value = res.data.data || res.data;
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat detail kasus.';
    } finally {
        loading.value = false;
    }
};

const handleAction = async (action, payload = {}) => {
    actionLoading.value = action;
    actionError.value = null;
    actionSuccess.value = null;
    try {
        const endpoints = {
            approve: `/cases/${route.params.id}/quotation/approve`,
            reject: `/cases/${route.params.id}/quotation/reject`,
            cancel: `/cases/${route.params.id}/cancel`,
            confirm: `/cases/${route.params.id}/confirm-completion`,
            dispute: `/cases/${route.params.id}/dispute`,
        };
        const res = await api.post(endpoints[action], payload);
        actionSuccess.value = res.data?.message || 'Aksi berhasil diproses.';
        if (action === 'dispute') {
            showDisputeForm.value = false;
            disputeReason.value = '';
        }
        await fetchCase();
    } catch (err) {
        const errors = err.response?.data?.errors;
        actionError.value = errors ? Object.values(errors).flat()[0] : (err.response?.data?.message || 'Aksi gagal. Silakan coba lagi.');
    } finally {
        actionLoading.value = null;
    }
};

const handleDisputeSubmit = async () => {
    const reason = disputeReason.value.trim();
    if (!reason) {
        actionError.value = 'Mohon isi alasan keberatan terlebih dahulu.';
        return;
    }
    await handleAction('dispute', { dispute_reason: reason });
};

const handleCancelCase = async () => {
    if (!window.confirm('Yakin ingin membatalkan kasus ini? Jika ada dana escrow yang tertahan, dana akan dikembalikan ke dompet Anda.')) {
        return;
    }
    await handleAction('cancel', { cancellation_reason: 'Dibatalkan oleh klien.' });
};

const handleOpenDocument = async (doc, preview = false) => {
    if (openingDocId.value) return;
    actionError.value = null;
    openingDocId.value = doc.id;
    try {
        await openCaseDocument(api, `/cases/${route.params.id}/documents/${doc.id}`, doc, { preview });
    } catch (err) {
        actionError.value = err.response?.data?.message || 'Gagal membuka dokumen kasus.';
    } finally {
        openingDocId.value = null;
    }
};

const handleUploadDocument = async () => {
    if (!docFile.value || uploadingDoc.value) return;
    uploadingDoc.value = true;
    actionError.value = null;
    actionSuccess.value = null;
    try {
        const fd = new FormData();
        fd.append('file', docFile.value);
        fd.append('document_type', docType.value);
        const res = await api.post(`/cases/${route.params.id}/documents`, fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        docFile.value = null;
        docKey.value += 1;
        actionSuccess.value = res.data?.message || 'Dokumen berhasil diunggah.';
        await fetchCase();
    } catch (err) {
        const errors = err.response?.data?.errors;
        actionError.value = errors ? Object.values(errors).flat()[0] : (err.response?.data?.message || 'Gagal mengunggah dokumen.');
    } finally {
        uploadingDoc.value = false;
    }
};

const handleSubmitReview = async () => {
    if (submittingReview.value) return;
    submittingReview.value = true;
    actionError.value = null;
    actionSuccess.value = null;
    try {
        const res = await api.post(`/cases/${route.params.id}/review`, {
            rating: reviewRating.value,
            comment: reviewComment.value.trim() || null,
        });
        actionSuccess.value = res.data?.message || 'Terima kasih atas ulasan Anda.';
        reviewComment.value = '';
        await fetchCase();
    } catch (err) {
        const errors = err.response?.data?.errors;
        actionError.value = errors ? Object.values(errors).flat()[0] : (err.response?.data?.message || 'Gagal menyimpan ulasan.');
    } finally {
        submittingReview.value = false;
    }
};

onMounted(fetchCase);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-4xl mx-auto space-y-6">

            <!-- Back -->
            <button
                @click="router.push('/client')"
                class="inline-flex items-center gap-2 text-sm text-slate-500 hover:text-slate-900 transition-colors"
            >
                <ArrowLeft class="w-4 h-4" />
                Kembali ke Dashboard
            </button>

            <!-- Loading -->
            <div v-if="loading" class="flex items-center justify-center py-20">
                <Loader2 class="w-8 h-8 animate-spin text-[#fc5000]" />
            </div>

            <!-- Error -->
            <Alert v-else-if="error" variant="destructive">
                <AlertTriangle class="w-4 h-4" />
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <!-- Case Content -->
            <template v-else-if="caseData">
                <!-- Header Card -->
                <Card class="border border-slate-200 shadow-sm overflow-hidden">
                    <div class="bg-gradient-to-r from-slate-900 to-slate-800 p-6 sm:p-8 text-white">
                        <div class="flex flex-col sm:flex-row sm:items-start justify-between gap-4">
                            <div class="space-y-2">
                                <div class="flex items-center gap-2 text-slate-400 text-xs">
                                    <Hash class="w-3.5 h-3.5" />
                                    <span>{{ caseData.case_number || `#${caseData.id}` }}</span>
                                </div>
                                <h1 class="text-xl sm:text-2xl font-bold">
                                    {{ caseData.title }}
                                </h1>
                                <div class="flex flex-wrap items-center gap-3 text-sm text-slate-300">
                                    <span class="flex items-center gap-1.5">
                                        <Tag class="w-3.5 h-3.5" />
                                        {{ caseData.category || 'Umum' }}
                                    </span>
                                    <span class="flex items-center gap-1.5">
                                        <Calendar class="w-3.5 h-3.5" />
                                        {{ formatDate(caseData.submitted_at || caseData.created_at) }}
                                    </span>
                                </div>
                            </div>
                            <Badge :class="statusBadge.color" class="px-3 py-1 text-xs font-semibold rounded-full shrink-0">
                                {{ statusBadge.label }}
                            </Badge>
                        </div>
                    </div>

                    <!-- Timeline Progress -->
                    <div class="p-6 bg-white border-b border-slate-100">
                        <div class="flex items-center justify-between">
                            <div
                                v-for="(step, idx) in timelineSteps"
                                :key="step.key"
                                class="flex items-center flex-1"
                            >
                                <div class="flex flex-col items-center text-center">
                                    <div
                                        class="w-9 h-9 rounded-full flex items-center justify-center mb-1.5 transition-all"
                                        :class="currentStep >= idx + 1
                                            ? 'bg-[#fc5000] text-white shadow-sm'
                                            : 'bg-slate-100 text-slate-400'"
                                    >
                                        <component :is="step.icon" class="w-4 h-4" />
                                    </div>
                                    <span class="text-[10px] sm:text-xs font-medium"
                                        :class="currentStep >= idx + 1 ? 'text-slate-900' : 'text-slate-400'">
                                        {{ step.label }}
                                    </span>
                                </div>
                                <div
                                    v-if="idx < timelineSteps.length - 1"
                                    class="flex-1 h-0.5 mx-2 rounded-full transition-colors"
                                    :class="currentStep > idx + 1 ? 'bg-[#fc5000]' : 'bg-slate-200'"
                                />
                            </div>
                        </div>
                    </div>
                </Card>

                <!-- Action Feedback -->
                <Alert v-if="actionSuccess" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                    <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                    <AlertDescription>{{ actionSuccess }}</AlertDescription>
                </Alert>

                <Alert v-if="actionError" variant="destructive">
                    <AlertTriangle class="w-4 h-4" />
                    <AlertDescription>{{ actionError }}</AlertDescription>
                </Alert>

                <!-- Content Grid -->
                <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
                    <!-- Left: Description + Documents -->
                    <div class="lg:col-span-2 space-y-6">
                        <!-- Description -->
                        <Card class="border border-slate-200 shadow-sm">
                            <CardContent class="p-6 space-y-4">
                                <h3 class="font-semibold text-slate-900 flex items-center gap-2">
                                    <FileText class="w-4 h-4 text-[#fc5000]" />
                                    Deskripsi Kasus
                                </h3>
                                <p class="text-sm text-slate-600 leading-relaxed whitespace-pre-line">
                                    {{ caseData.description }}
                                </p>
                            </CardContent>
                        </Card>

                        <!-- Quotation Card (pending client approval) -->
                        <Card v-if="caseData.quotation_status === 'pending_client_approval' && caseData.proposed_fee" class="border-2 border-orange-300 shadow-sm bg-orange-50/50">
                            <CardContent class="p-6 space-y-4">
                                <h3 class="font-semibold text-slate-900 flex items-center gap-2">
                                    <DollarSign class="w-4 h-4 text-orange-600" />
                                    Penawaran Biaya Advokat
                                </h3>
                                <div class="bg-white rounded-xl p-4 border border-orange-200">
                                    <div class="text-2xl font-bold text-slate-900">
                                        {{ formatCurrency(caseData.proposed_fee) }}
                                    </div>
                                    <p v-if="caseData.fee_notes" class="text-sm text-slate-600 mt-2">
                                        {{ caseData.fee_notes }}
                                    </p>
                                </div>
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <Button
                                        @click="handleAction('approve')"
                                        :disabled="actionLoading !== null"
                                        class="bg-emerald-600 hover:bg-emerald-700 text-white gap-2 flex-1 min-h-[44px]"
                                    >
                                        <Loader2 v-if="actionLoading === 'approve'" class="w-4 h-4 animate-spin" />
                                        <CheckCircle2 v-else class="w-4 h-4" />
                                        Setujui Penawaran
                                    </Button>
                                    <Button
                                        @click="handleAction('reject', { reason: 'Penawaran ditolak oleh klien.' })"
                                        :disabled="actionLoading !== null"
                                        variant="outline"
                                        class="gap-2 border-red-300 text-red-600 hover:bg-red-50 flex-1 min-h-[44px]"
                                    >
                                        <XCircle class="w-4 h-4" />
                                        Tolak
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>

                        <!-- Completion Actions -->
                        <Card v-if="caseData.status === 'awaiting_confirmation'" class="border-2 border-teal-300 shadow-sm bg-teal-50/50">
                            <CardContent class="p-6 space-y-4">
                                <h3 class="font-semibold text-slate-900 flex items-center gap-2">
                                    <CheckCircle2 class="w-4 h-4 text-teal-600" />
                                    Expert Telah Menyelesaikan Kasus
                                </h3>
                                <p class="text-sm text-slate-600">
                                    Paralegal/Advokat telah menandai kasus ini sebagai selesai. Silakan tinjau hasil pekerjaan lalu konfirmasi atau ajukan sengketa jika ada ketidaksesuaian.
                                </p>
                                <div v-if="caseData.completion_notes" class="bg-white rounded-xl p-4 border border-teal-200 text-sm text-slate-700 whitespace-pre-line">
                                    <p class="text-xs font-semibold uppercase tracking-wider text-teal-700 mb-1">Catatan Penyelesaian</p>
                                    {{ caseData.completion_notes }}
                                </div>
                                <div class="flex flex-col sm:flex-row gap-3">
                                    <Button
                                        @click="handleAction('confirm')"
                                        :disabled="actionLoading !== null"
                                        class="bg-emerald-600 hover:bg-emerald-700 text-white gap-2 flex-1 min-h-[44px]"
                                    >
                                        <Loader2 v-if="actionLoading === 'confirm'" class="w-4 h-4 animate-spin" />
                                        <CheckCircle2 v-else class="w-4 h-4" />
                                        Konfirmasi Selesai
                                    </Button>
                                    <Button
                                        @click="showDisputeForm = !showDisputeForm"
                                        :disabled="actionLoading !== null"
                                        variant="outline"
                                        class="gap-2 border-red-300 text-red-600 hover:bg-red-50 flex-1 min-h-[44px]"
                                    >
                                        <AlertTriangle class="w-4 h-4" />
                                        Ajukan Sengketa
                                    </Button>
                                </div>

                                <div v-if="showDisputeForm" class="pt-3 border-t border-teal-200 space-y-3">
                                    <label for="dispute-reason" class="text-xs font-semibold uppercase tracking-wider text-slate-700">
                                        Alasan Keberatan / Sengketa
                                    </label>
                                    <Textarea
                                        id="dispute-reason"
                                        v-model="disputeReason"
                                        rows="3"
                                        placeholder="Jelaskan ketidaksesuaian hasil penanganan kasus agar tim admin dapat meninjau..."
                                    />
                                    <div class="flex justify-end gap-2">
                                        <Button type="button" variant="outline" size="sm" @click="showDisputeForm = false" class="min-h-[40px]">
                                            Batal
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            :disabled="actionLoading !== null || !disputeReason.trim()"
                                            @click="handleDisputeSubmit"
                                            class="bg-red-600 hover:bg-red-700 text-white min-h-[40px] gap-1.5"
                                        >
                                            <Loader2 v-if="actionLoading === 'dispute'" class="w-4 h-4 animate-spin" />
                                            Kirim Keberatan
                                        </Button>
                                    </div>
                                </div>
                            </CardContent>
                        </Card>

                        <!-- Client Rating & Review (when completed) -->
                        <Card v-if="caseData.status === 'completed'" class="border border-amber-200 shadow-sm bg-amber-50/40">
                            <CardContent class="p-6 space-y-4">
                                <h3 class="font-semibold text-slate-900 flex items-center gap-2">
                                    <Star class="w-4 h-4 text-amber-500 fill-amber-500" />
                                    Ulasan &amp; Rating Penanganan
                                </h3>

                                <div v-if="caseData.review" class="bg-white rounded-xl p-4 border border-amber-200 space-y-2">
                                    <div class="flex items-center gap-1" :aria-label="`Rating ${caseData.review.rating} dari 5`">
                                        <Star
                                            v-for="n in 5"
                                            :key="n"
                                            class="w-4 h-4"
                                            :class="n <= caseData.review.rating ? 'text-amber-500 fill-amber-500' : 'text-slate-300'"
                                        />
                                        <span class="ml-2 text-xs font-semibold text-slate-700">{{ caseData.review.rating }}/5</span>
                                    </div>
                                    <p v-if="caseData.review.comment" class="text-sm text-slate-600 whitespace-pre-line">
                                        {{ caseData.review.comment }}
                                    </p>
                                    <p v-else class="text-xs text-slate-400">Ulasan sudah dikirim.</p>
                                </div>

                                <form v-else @submit.prevent="handleSubmitReview" class="space-y-4">
                                    <p class="text-sm text-slate-600">
                                        Kasus Anda telah selesai. Berikan penilaian untuk membantu kualitas layanan Paralegal/Advokat RCI.
                                    </p>
                                    <div class="flex items-center gap-1.5">
                                        <button
                                            v-for="n in 5"
                                            :key="n"
                                            type="button"
                                            @click="reviewRating = n"
                                            :aria-label="`Beri ${n} bintang`"
                                            class="p-1.5 rounded-lg hover:bg-amber-100 transition-colors min-w-[44px] min-h-[44px] flex items-center justify-center"
                                        >
                                            <Star
                                                class="w-6 h-6 transition-colors"
                                                :class="n <= reviewRating ? 'text-amber-500 fill-amber-500' : 'text-slate-300'"
                                            />
                                        </button>
                                        <span class="ml-2 text-sm font-semibold text-slate-700">{{ reviewRating }} / 5</span>
                                    </div>
                                    <Textarea
                                        v-model="reviewComment"
                                        rows="3"
                                        maxlength="1000"
                                        placeholder="Tulis pengalaman Anda selama penanganan kasus (opsional)..."
                                        class="bg-white"
                                    />
                                    <Button
                                        type="submit"
                                        :disabled="submittingReview"
                                        class="bg-[#fc5000] hover:bg-[#e04700] text-white rounded-full min-h-[44px] px-6 gap-2"
                                    >
                                        <Loader2 v-if="submittingReview" class="w-4 h-4 animate-spin" />
                                        <Star v-else class="w-4 h-4" />
                                        {{ submittingReview ? 'Mengirim...' : 'Kirim Rating & Ulasan' }}
                                    </Button>
                                </form>
                            </CardContent>
                        </Card>

                        <!-- Documents -->
                        <Card class="border border-slate-200 shadow-sm">
                            <CardContent class="p-6 space-y-4">
                                <h3 class="font-semibold text-slate-900 flex items-center gap-2">
                                    <Upload class="w-4 h-4 text-[#fc5000]" />
                                    Dokumen Pendukung ({{ caseData.documents?.length || 0 }})
                                </h3>
                                <div v-if="caseData.documents && caseData.documents.length > 0" class="space-y-2">
                                    <div
                                        v-for="doc in caseData.documents"
                                        :key="doc.id"
                                        class="flex items-center justify-between gap-3 p-3 bg-slate-50 rounded-lg text-sm"
                                    >
                                        <div class="flex items-center gap-3 min-w-0">
                                            <FileText class="w-4 h-4 text-[#fc5000] shrink-0" />
                                            <span class="text-slate-700 truncate font-medium" :title="doc.file_name || doc.original_name || doc.filename">
                                                {{ doc.file_name || doc.original_name || doc.filename || 'Dokumen' }}
                                            </span>
                                        </div>
                                        <div class="flex items-center gap-1.5 shrink-0">
                                            <Button
                                                v-if="isPreviewableDocument(doc)"
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                :disabled="openingDocId === doc.id"
                                                @click="handleOpenDocument(doc, true)"
                                                class="h-9 px-3 text-xs gap-1.5"
                                            >
                                                <Loader2 v-if="openingDocId === doc.id" class="w-3.5 h-3.5 animate-spin" />
                                                <Eye v-else class="w-3.5 h-3.5 text-[#fc5000]" />
                                                Lihat
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                :disabled="openingDocId === doc.id"
                                                @click="handleOpenDocument(doc, false)"
                                                title="Unduh dokumen"
                                                class="h-9 px-2.5 text-xs text-slate-600 hover:text-slate-900"
                                            >
                                                <Download class="w-4 h-4" />
                                            </Button>
                                        </div>
                                    </div>
                                </div>
                                <p v-else class="text-xs text-slate-500">
                                    Belum ada dokumen pendukung yang diunggah untuk kasus ini.
                                </p>

                                <form
                                    v-if="!['completed', 'cancelled'].includes(caseData.status)"
                                    @submit.prevent="handleUploadDocument"
                                    class="pt-4 border-t border-slate-100 space-y-3"
                                >
                                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                        <select
                                            v-model="docType"
                                            aria-label="Jenis dokumen"
                                            class="h-11 rounded-lg border border-slate-200 bg-white px-3 text-sm text-slate-700"
                                        >
                                            <option v-for="t in docTypes" :key="t.value" :value="t.value">{{ t.label }}</option>
                                        </select>
                                        <input
                                            :key="docKey"
                                            type="file"
                                            accept=".jpg,.jpeg,.png,.pdf,.doc,.docx"
                                            @change="(e) => { docFile = e.target.files?.[0] || null; }"
                                            class="block w-full text-xs text-slate-600 file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-slate-100 file:text-slate-700 border border-slate-200 rounded-lg p-1.5 bg-white"
                                        />
                                    </div>
                                    <div class="flex items-center justify-between gap-3 flex-wrap">
                                        <span class="text-[11px] text-slate-400">Format: JPG, PNG, PDF, DOC, DOCX (maks. 10MB).</span>
                                        <Button
                                            type="submit"
                                            size="sm"
                                            variant="outline"
                                            :disabled="!docFile || uploadingDoc"
                                            class="rounded-full min-h-[40px] gap-1.5"
                                        >
                                            <Loader2 v-if="uploadingDoc" class="w-4 h-4 animate-spin" />
                                            <Upload v-else class="w-4 h-4" />
                                            {{ uploadingDoc ? 'Mengunggah...' : 'Unggah Dokumen' }}
                                        </Button>
                                    </div>
                                </form>
                            </CardContent>
                        </Card>
                    </div>

                    <!-- Right Sidebar -->
                    <div class="space-y-6">
                        <!-- Chat CTA -->
                        <Card class="border border-slate-200 shadow-sm">
                            <CardContent class="p-6 text-center space-y-4">
                                <div class="w-12 h-12 rounded-full bg-[#fc5000]/10 text-[#fc5000] flex items-center justify-center mx-auto">
                                    <MessageSquare class="w-6 h-6" />
                                </div>
                                <div>
                                    <h4 class="font-semibold text-slate-900 text-sm">Chat Room Kasus</h4>
                                    <p class="text-xs text-slate-500 mt-1">Komunikasi langsung dengan Paralegal atau Advokat yang menangani kasus Anda.</p>
                                </div>
                                <router-link :to="`/client/cases/${route.params.id}/chat`">
                                    <Button class="w-full bg-[#fc5000] hover:bg-[#e04700] text-white rounded-xl gap-2">
                                        <MessageSquare class="w-4 h-4" />
                                        Buka Chat
                                    </Button>
                                </router-link>
                            </CardContent>
                        </Card>

                        <!-- Expert Info -->
                        <Card v-if="caseData.expert" class="border border-slate-200 shadow-sm">
                            <CardContent class="p-6 space-y-4">
                                <h4 class="font-semibold text-slate-900 text-sm flex items-center gap-2">
                                    <Scale class="w-4 h-4 text-indigo-600" />
                                    Ahli Hukum
                                </h4>
                                <div class="flex items-center gap-3">
                                    <div class="w-10 h-10 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center font-bold text-sm">
                                        {{ (caseData.expert.name || 'E').charAt(0).toUpperCase() }}
                                    </div>
                                    <div>
                                        <p class="text-sm font-medium text-slate-900">{{ caseData.expert.name }}</p>
                                        <p class="text-xs text-slate-500 capitalize">{{ caseData.expert.role || 'Paralegal' }}</p>
                                    </div>
                                </div>
                                <div v-if="caseData.expert.expert_profile" class="text-xs text-slate-500 space-y-1 pt-2 border-t border-slate-100">
                                    <p v-if="expertSpecializations">
                                        <strong>Spesialisasi:</strong> {{ expertSpecializations }}
                                    </p>
                                    <p v-if="caseData.expert.expert_profile.license_number">
                                        <strong>Lisensi:</strong> {{ caseData.expert.expert_profile.license_number }}
                                    </p>
                                </div>
                            </CardContent>
                        </Card>

                        <!-- Cancel Button -->
                        <Button
                            v-if="['submitted', 'assigned'].includes(caseData.status)"
                            @click="handleCancelCase"
                            :disabled="actionLoading !== null"
                            variant="outline"
                            class="w-full gap-2 border-red-200 text-red-600 hover:bg-red-50 rounded-xl min-h-[44px]"
                        >
                            <Ban class="w-4 h-4" />
                            Batalkan Kasus
                        </Button>
                    </div>
                </div>
            </template>
        </div>
    </div>
</template>
