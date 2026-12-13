<script setup>
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useAuthStore } from '@/stores/auth';
import api from '@/services/api';
import { formatRichText } from '@/utils/format-setting';
import { Button } from '@/components/ui/button';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { ShieldCheck, Clock, AlertCircle, Upload, CheckCircle2 } from 'lucide-vue-next';

const router = useRouter();
const auth = useAuthStore();

const loading = ref(true);
const error = ref('');
const profile = ref(null);
const sopContent = ref('');
const formattedSop = computed(() => formatRichText(sopContent.value));
const file = ref(null);
const fileKey = ref(0);
const submitting = ref(false);
const submitError = ref('');
const submitSuccess = ref('');

const fetchState = async () => {
    loading.value = true;
    error.value = '';
    try {
        const [profRes, sopRes] = await Promise.all([
            api.get('/profile'),
            api.get('/settings/paralegal_sop').catch(() => ({ data: { data: '' } })),
        ]);

        const user = profRes.data?.data || profRes.data;
        profile.value = user?.expert_profile || null;
        sopContent.value = sopRes.data?.data || '';
    } catch (err) {
        error.value = err.response?.data?.message || 'Gagal memuat status verifikasi.';
    } finally {
        loading.value = false;
    }
};

const handleUpload = async () => {
    submitError.value = '';
    submitSuccess.value = '';
    if (!file.value) {
        submitError.value = 'Kartu Anggota wajib dipilih terlebih dahulu.';
        return;
    }

    submitting.value = true;
    try {
        const fd = new FormData();
        fd.append('license_card', file.value);

        const res = await api.post('/auth/resubmit-documents', fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });

        submitSuccess.value = res.data?.message || 'Kartu Anggota berhasil diunggah. Menunggu tinjauan admin.';
        file.value = null;
        fileKey.value += 1;
        await auth.fetchUser();
        await fetchState();
    } catch (err) {
        const errors = err.response?.data?.errors;
        submitError.value = errors ? Object.values(errors).flat()[0] : (err.response?.data?.message || 'Gagal mengunggah Kartu Anggota.');
    } finally {
        submitting.value = false;
    }
};

onMounted(fetchState);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-4xl mx-auto space-y-6">
            <div class="bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                    Verifikasi Paralegal
                </Badge>
                <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                    SOP &amp; KARTU ANGGOTA
                </h1>
                <p class="text-sm text-black/60 mt-1">
                    Unggah Kartu Anggota Paralegal Anda untuk verifikasi admin agar dapat mengakses antrean konsultasi dan marketplace.
                </p>
            </div>

            <div v-if="loading" class="h-64 bg-black/5 rounded-2xl animate-pulse" />

            <Alert v-else-if="error" variant="destructive">
                <AlertCircle class="w-4 h-4" />
                <AlertTitle>Gagal Memuat</AlertTitle>
                <AlertDescription>{{ error }}</AlertDescription>
            </Alert>

            <Card v-else-if="profile?.verification_status === 'approved'" class="bg-white border border-emerald-200 p-8 text-center space-y-4">
                <ShieldCheck class="w-12 h-12 mx-auto text-emerald-600" />
                <h2 class="text-xl font-bold text-[#070607]">Akun Paralegal Terverifikasi</h2>
                <p class="text-sm text-black/65 max-w-md mx-auto">
                    Kartu Anggota Anda telah disetujui admin. Anda sudah dapat menerima konsultasi dan mengambil kasus di marketplace.
                </p>
                <Button @click="router.push('/paralegal')" class="rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white min-h-[44px] px-6">
                    Buka Workspace Paralegal
                </Button>
            </Card>

            <Card v-else-if="profile?.verification_status === 'pending' && profile?.has_documents" class="bg-white border border-amber-200 p-8 text-center space-y-3">
                <Clock class="w-12 h-12 mx-auto text-amber-600" />
                <h2 class="text-xl font-bold text-[#070607]">Sedang Ditinjau Admin</h2>
                <p class="text-sm text-black/65 max-w-md mx-auto">
                    Kartu Anggota Anda telah kami terima dan sedang dalam proses verifikasi. Anda akan menerima notifikasi begitu disetujui.
                </p>
            </Card>

            <Card v-else class="bg-white border border-black/10">
                <CardHeader>
                    <CardTitle class="text-xl font-bold text-[#070607]">Unggah Kartu Anggota Paralegal</CardTitle>
                    <CardDescription>
                        Format yang diterima: JPG, JPEG, PNG, atau PDF (maksimal 5MB).
                    </CardDescription>
                </CardHeader>
                <CardContent class="space-y-6">
                    <Alert v-if="profile?.verification_status === 'rejected'" variant="destructive">
                        <AlertCircle class="w-4 h-4" />
                        <AlertTitle>Pendaftaran Sebelumnya Ditolak</AlertTitle>
                        <AlertDescription>
                            {{ profile.rejection_reason || 'Silakan unggah ulang Kartu Anggota yang jelas dan valid.' }}
                        </AlertDescription>
                    </Alert>

                    <div v-if="formattedSop" class="p-4 sm:p-5 rounded-xl bg-[#f7f6f2] border border-black/10 text-sm text-black/80 leading-relaxed space-y-2">
                        <p class="text-xs font-semibold uppercase tracking-wider text-black/60">Standar Operasional Prosedur (SOP)</p>
                        <div class="whitespace-pre-line">{{ formattedSop }}</div>
                    </div>

                    <Alert v-if="submitSuccess" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                        <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                        <AlertDescription>{{ submitSuccess }}</AlertDescription>
                    </Alert>

                    <Alert v-if="submitError" variant="destructive">
                        <AlertCircle class="w-4 h-4" />
                        <AlertDescription>{{ submitError }}</AlertDescription>
                    </Alert>

                    <form @submit.prevent="handleUpload" class="space-y-4">
                        <div class="space-y-1.5">
                            <label for="membership-card" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                File Kartu Anggota (JPG/PNG/PDF maks. 5MB)
                            </label>
                            <input
                                :key="fileKey"
                                id="membership-card"
                                type="file"
                                accept=".jpg,.jpeg,.png,.pdf"
                                required
                                @change="(e) => { file = e.target.files?.[0] || null; }"
                                class="block w-full text-sm text-black/70 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-[#f7f6f2] file:text-[#070607] border border-black/15 rounded-lg p-1.5 bg-white"
                            />
                        </div>

                        <Button type="submit" :disabled="!file || submitting" class="w-full min-h-[48px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white gap-2">
                            <Upload class="w-4 h-4" />
                            {{ submitting ? 'Mengunggah...' : 'Setujui SOP & Kirim Kartu Anggota' }}
                        </Button>
                    </form>
                </CardContent>
            </Card>
        </div>
    </div>
</template>
