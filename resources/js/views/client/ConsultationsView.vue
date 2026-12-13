<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import {
    MessageSquare,
    Crown,
    Plus,
    RefreshCw,
    AlertCircle,
    ArrowRight,
    Clock,
} from 'lucide-vue-next';

const router = useRouter();

const loading = ref(true);
const error = ref(null);
const isPro = ref(false);
const consultations = ref([]);

const showForm = ref(false);
const title = ref('');
const category = ref('general');
const description = ref('');
const consent = ref(false);
const submitting = ref(false);
const formError = ref('');

const categories = [
    { value: 'general', label: 'Hukum Perdata / Umum' },
    { value: 'criminal', label: 'Hukum Pidana' },
    { value: 'family', label: 'Hukum Keluarga' },
    { value: 'corporate', label: 'Hukum Perusahaan' },
    { value: 'property', label: 'Hukum Properti' },
    { value: 'labor', label: 'Hukum Ketenagakerjaan' },
    { value: 'tax', label: 'Hukum Pajak' },
    { value: 'intellectual_property', label: 'Kekayaan Intelektual' },
    { value: 'immigration', label: 'Hukum Imigrasi' },
];

const statusMeta = (status) => {
    const map = {
        queued: { label: 'Menunggu Paralegal', cls: 'bg-amber-100 text-amber-800 border-amber-200' },
        assigned: { label: 'Paralegal Ditugaskan', cls: 'bg-blue-100 text-blue-800 border-blue-200' },
        in_progress: { label: 'Berlangsung', cls: 'bg-orange-100 text-orange-800 border-orange-200' },
        completed: { label: 'Selesai', cls: 'bg-emerald-100 text-emerald-800 border-emerald-200' },
        cancelled: { label: 'Dibatalkan', cls: 'bg-slate-100 text-slate-700 border-slate-200' },
    };
    return map[status] || { label: status, cls: 'bg-slate-100 text-slate-700 border-slate-200' };
};

const categoryLabel = (val) => categories.find((c) => c.value === val)?.label || val;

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

const canSubmit = computed(() => {
    return title.value.trim() && description.value.trim() && consent.value && !submitting.value;
});

const fetchData = async () => {
    loading.value = true;
    error.value = null;
    try {
        const [memRes, listRes] = await Promise.all([
            api.get('/rci/membership'),
            api.get('/rci/consultations'),
        ]);

        isPro.value = Boolean(memRes.data?.data?.status?.is_pro);
        const payload = listRes.data?.data;
        consultations.value = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat daftar konsultasi.';
    } finally {
        loading.value = false;
    }
};

const handleCreate = async () => {
    formError.value = '';
    submitting.value = true;
    try {
        const res = await api.post('/rci/consultations', {
            title: title.value.trim(),
            category: category.value,
            description: description.value.trim(),
            consent: consent.value,
        });

        const created = res.data?.data;
        title.value = '';
        description.value = '';
        consent.value = false;
        showForm.value = false;

        if (created?.public_ref) {
            router.push(`/client/consultations/${created.public_ref}`);
        } else {
            await fetchData();
        }
    } catch (err) {
        const errors = err.response?.data?.errors;
        if (errors) {
            formError.value = Object.values(errors).flat()[0] || 'Data konsultasi tidak valid.';
        } else {
            formError.value = err.response?.data?.message || 'Gagal mengajukan konsultasi.';
        }
    } finally {
        submitting.value = false;
    }
};

onMounted(fetchData);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-6xl mx-auto space-y-8">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <div>
                    <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                        Konsultasi Membership
                    </Badge>
                    <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                        KONSULTASI PARALEGAL
                    </h1>
                    <p class="text-sm text-black/60 mt-1">
                        Ajukan pertanyaan hukum langsung ke paralegal terverifikasi sebagai bagian dari membership RCI Anda.
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <Button
                        v-if="isPro"
                        @click="showForm = !showForm"
                        class="gap-2 rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px]"
                    >
                        <Plus class="w-4 h-4" />
                        {{ showForm ? 'Tutup Form' : 'Ajukan Konsultasi' }}
                    </Button>
                    <router-link v-else to="/client/membership">
                        <Button class="gap-2 rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px]">
                            <Crown class="w-4 h-4" />
                            Aktifkan Membership
                        </Button>
                    </router-link>
                    <Button variant="ghost" @click="fetchData" :disabled="loading" class="gap-2 rounded-full min-h-[44px]">
                        <RefreshCw class="w-4 h-4" :class="{ 'animate-spin': loading }" />
                        Muat Ulang
                    </Button>
                </div>
            </div>

            <Alert v-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Gagal Memuat Data</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <Card v-if="!loading && !isPro" class="bg-white border border-orange-200 p-6">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                    <div class="space-y-1">
                        <h2 class="text-lg font-bold text-[#070607]">Membership Diperlukan untuk Konsultasi Baru</h2>
                        <p class="text-sm text-black/65">
                            Aktifkan membership RCI untuk mengajukan konsultasi langsung dengan paralegal dan menikmati kuota AI harian.
                        </p>
                    </div>
                    <router-link to="/client/membership">
                        <Button class="rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px]">
                            Lihat Membership
                        </Button>
                    </router-link>
                </div>
            </Card>

            <Card v-if="showForm && isPro" class="bg-white border border-black/10">
                <CardHeader>
                    <CardTitle class="text-xl font-bold text-[#070607]">Ajukan Konsultasi Baru</CardTitle>
                    <CardDescription>
                        Konsultasi akan masuk antrean paralegal terverifikasi. Anda tetap dapat membatalkan sebelum chat dimulai.
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <Alert v-if="formError" variant="destructive" class="mb-4">
                        <AlertCircle class="w-4 h-4" />
                        <AlertTitle>Gagal Mengajukan</AlertTitle>
                        <AlertDescription>{{ formError }}</AlertDescription>
                    </Alert>

                    <form @submit.prevent="handleCreate" class="space-y-4">
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div class="space-y-1.5">
                                <label for="consult-title" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Judul Konsultasi
                                </label>
                                <Input id="consult-title" v-model="title" type="text" maxlength="255" placeholder="Contoh: Konsultasi perjanjian sewa rumah" required />
                            </div>

                            <div class="space-y-1.5">
                                <label for="consult-category" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Kategori Hukum
                                </label>
                                <select
                                    id="consult-category"
                                    v-model="category"
                                    class="h-10 w-full rounded-md border border-black/15 bg-white px-3 text-sm text-[#070607]"
                                >
                                    <option v-for="c in categories" :key="c.value" :value="c.value">{{ c.label }}</option>
                                </select>
                            </div>
                        </div>

                        <div class="space-y-1.5">
                            <label for="consult-desc" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                Uraian Singkat Permasalahan
                            </label>
                            <Textarea
                                id="consult-desc"
                                v-model="description"
                                rows="4"
                                maxlength="2000"
                                placeholder="Jelaskan kronologi dan pertanyaan utama Anda (tanpa lampiran dokumen)."
                                required
                            />
                        </div>

                        <label class="flex items-start gap-3 p-3.5 rounded-xl bg-[#f7f6f2] border border-black/10 cursor-pointer">
                            <input v-model="consent" type="checkbox" class="mt-1 h-4 w-4 accent-[#fc5000]" required />
                            <span class="text-xs sm:text-sm text-black/75 leading-relaxed">
                                Saya memahami bahwa sesi konsultasi ini merupakan informasi dan pendampingan awal oleh paralegal dalam lingkup membership RCI, bukan representasi pengadilan atau review dokumen berbayar.
                            </span>
                        </label>

                        <div class="flex flex-wrap justify-end gap-3 pt-2">
                            <Button type="button" variant="outline" @click="showForm = false" class="rounded-full min-h-[44px]">
                                Batal
                            </Button>
                            <Button type="submit" :disabled="!canSubmit" class="rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px] px-6">
                                {{ submitting ? 'Mengirim...' : 'Kirim Permintaan Konsultasi' }}
                            </Button>
                        </div>
                    </form>
                </CardContent>
            </Card>

            <div v-if="loading" class="space-y-3">
                <div v-for="i in 3" :key="i" class="h-24 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <Card v-else-if="consultations.length === 0" class="bg-white border border-black/10 p-12 text-center">
                <MessageSquare class="w-10 h-10 mx-auto text-black/30 mb-3" />
                <h3 class="text-lg font-bold text-[#070607]">Belum Ada Konsultasi</h3>
                <p class="text-sm text-black/60 mt-1 max-w-md mx-auto">
                    Anda belum pernah mengajukan konsultasi membership. Gunakan tombol di atas untuk mulai berkonsultasi.
                </p>
            </Card>

            <div v-else class="grid grid-cols-1 gap-4">
                <router-link
                    v-for="item in consultations"
                    :key="item.public_ref"
                    :to="`/client/consultations/${item.public_ref}`"
                    class="block group"
                >
                    <Card class="p-5 bg-white border border-black/10 hover:border-[#fc5000]/50 transition-colors">
                        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
                            <div class="space-y-1.5 min-w-0">
                                <div class="flex items-center gap-2 flex-wrap">
                                    <span class="px-2.5 py-0.5 rounded-full text-xs font-medium border" :class="statusMeta(item.consultation_status).cls">
                                        {{ statusMeta(item.consultation_status).label }}
                                    </span>
                                    <Badge variant="outline" class="text-xs">{{ categoryLabel(item.category) }}</Badge>
                                </div>
                                <h3 class="font-bold text-base sm:text-lg text-[#070607] group-hover:text-[#fc5000] transition-colors truncate">
                                    {{ item.title }}
                                </h3>
                                <p class="text-sm text-black/60 line-clamp-2">{{ item.description }}</p>
                                <p class="text-xs text-black/45 flex items-center gap-1.5 pt-1">
                                    <Clock class="w-3.5 h-3.5" />
                                    Diajukan {{ formatDate(item.created_at) }}
                                </p>
                            </div>
                            <span class="inline-flex items-center gap-1 text-sm font-semibold text-[#fc5000] shrink-0">
                                Buka Detail
                                <ArrowRight class="w-4 h-4" />
                            </span>
                        </div>
                    </Card>
                </router-link>
            </div>
        </div>
    </div>
</template>
