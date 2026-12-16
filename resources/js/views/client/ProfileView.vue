<script setup>
import { computed, onMounted, ref } from 'vue';
import { useAuthStore } from '@/stores/auth';
import api from '@/services/api';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Alert, AlertTitle, AlertDescription } from '@/components/ui/alert';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';
import { User, Lock, Trash2, CheckCircle2, AlertCircle, Briefcase } from 'lucide-vue-next';

const auth = useAuthStore();

const loading = ref(true);
const profile = ref(null);

const name = ref('');
const phone = ref('');
const avatarFile = ref(null);
const avatarKey = ref(0);
const avatarBroken = ref(false);
const savingProfile = ref(false);
const profileMsg = ref('');
const profileErr = ref('');
const deletingAvatar = ref(false);

const currentPassword = ref('');
const newPassword = ref('');
const confirmPassword = ref('');
const savingPassword = ref(false);
const passwordMsg = ref('');
const passwordErr = ref('');

const expertBio = ref('');
const expertExperienceYears = ref(0);
const expertTagsInput = ref('');
const savingExpert = ref(false);
const expertMsg = ref('');
const expertErr = ref('');

const isExpert = computed(() => ['paralegal', 'lawyer'].includes(profile.value?.role || auth.role));
const presetTags = ['Perdata', 'Pidana', 'Keluarga', 'Perusahaan', 'Properti', 'Ketenagakerjaan', 'Pajak', 'Kekayaan Intelektual'];

const parseTags = (raw) =>
    String(raw || '')
        .split(',')
        .map((t) => t.trim())
        .filter(Boolean)
        .slice(0, 10);

const togglePresetTag = (tag) => {
    const current = parseTags(expertTagsInput.value);
    const exists = current.some((t) => t.toLowerCase() === tag.toLowerCase());
    const next = exists
        ? current.filter((t) => t.toLowerCase() !== tag.toLowerCase())
        : [...current, tag].slice(0, 10);
    expertTagsInput.value = next.join(', ');
};

const fetchProfile = async () => {
    loading.value = true;
    profileErr.value = '';
    try {
        const res = await api.get('/profile');
        const data = res.data?.data || res.data;
        profile.value = data;
        avatarBroken.value = false;
        name.value = data?.name || '';
        phone.value = data?.phone || '';
        const ep = data?.expert_profile;
        if (ep) {
            expertBio.value = ep.bio || '';
            expertExperienceYears.value = Number(ep.experience_years ?? 0);
            expertTagsInput.value = Array.isArray(ep.specialization_tags)
                ? ep.specialization_tags.join(', ')
                : (ep.specialization_tags || '');
        }
    } catch (err) {
        profileErr.value = err.response?.data?.message || 'Gagal memuat profil.';
    } finally {
        loading.value = false;
    }
};

const handleUpdateProfile = async () => {
    profileMsg.value = '';
    profileErr.value = '';
    savingProfile.value = true;

    try {
        const fd = new FormData();
        fd.append('name', name.value.trim());
        fd.append('phone', phone.value.trim());
        if (avatarFile.value) {
            fd.append('avatar', avatarFile.value);
        }

        const res = await api.post('/profile', fd, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });

        profile.value = res.data?.data || profile.value;
        avatarBroken.value = false;
        avatarFile.value = null;
        avatarKey.value += 1;
        profileMsg.value = res.data?.message || 'Profil berhasil diperbarui.';
        await auth.fetchUser();
    } catch (err) {
        const errors = err.response?.data?.errors;
        profileErr.value = errors ? Object.values(errors).flat()[0] : (err.response?.data?.message || 'Gagal memperbarui profil.');
    } finally {
        savingProfile.value = false;
    }
};

const handleDeleteAvatar = async () => {
    if (!confirm('Hapus foto profil Anda?')) return;
    deletingAvatar.value = true;
    profileMsg.value = '';
    profileErr.value = '';
    try {
        await api.delete('/profile/avatar');
        if (profile.value) profile.value.avatar_url = null;
        profileMsg.value = 'Foto profil berhasil dihapus.';
        await auth.fetchUser();
    } catch (err) {
        profileErr.value = err.response?.data?.message || 'Gagal menghapus foto profil.';
    } finally {
        deletingAvatar.value = false;
    }
};

const handleChangePassword = async () => {
    passwordMsg.value = '';
    passwordErr.value = '';

    if (newPassword.value !== confirmPassword.value) {
        passwordErr.value = 'Konfirmasi kata sandi baru tidak cocok.';
        return;
    }

    savingPassword.value = true;
    try {
        const res = await api.put('/profile/password', {
            current_password: currentPassword.value,
            password: newPassword.value,
            password_confirmation: confirmPassword.value,
        });

        passwordMsg.value = res.data?.message || 'Kata sandi berhasil diperbarui.';
        currentPassword.value = '';
        newPassword.value = '';
        confirmPassword.value = '';
    } catch (err) {
        const errors = err.response?.data?.errors;
        passwordErr.value = errors ? Object.values(errors).flat()[0] : (err.response?.data?.message || 'Gagal mengubah kata sandi.');
    } finally {
        savingPassword.value = false;
    }
};

const handleUpdateExpertProfile = async () => {
    expertMsg.value = '';
    expertErr.value = '';
    savingExpert.value = true;
    try {
        const res = await api.put('/profile/expert', {
            bio: expertBio.value.trim() || null,
            experience_years: Math.max(0, Math.min(60, Number(expertExperienceYears.value) || 0)),
            specialization_tags: parseTags(expertTagsInput.value),
        });
        if (profile.value && res.data?.data) {
            profile.value.expert_profile = res.data.data;
        }
        expertMsg.value = res.data?.message || 'Profil profesional berhasil diperbarui.';
        await auth.fetchUser();
    } catch (err) {
        const errors = err.response?.data?.errors;
        expertErr.value = errors ? Object.values(errors).flat()[0] : (err.response?.data?.message || 'Gagal memperbarui profil profesional.');
    } finally {
        savingExpert.value = false;
    }
};

onMounted(fetchProfile);
</script>

<template>
    <div class="min-h-screen bg-[#fafafa] py-8 px-4 sm:px-8">
        <div class="max-w-5xl mx-auto space-y-8">
            <div class="bg-[#f7f6f2] p-5 sm:p-8 rounded-2xl sm:rounded-3xl border border-black/10">
                <Badge variant="outline" class="mb-2 bg-white text-[#070607] border-black/20 font-medium text-xs">
                    Pengaturan Akun
                </Badge>
                <h1 class="font-display text-3xl sm:text-4xl font-bold tracking-tight text-[#070607]">
                    PROFIL SAYA
                </h1>
                <p class="text-sm text-black/60 mt-1">
                    Perbarui informasi kontak, foto profil, dan keamanan kata sandi akun RCI Anda.
                </p>
            </div>

            <div v-if="loading" class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <div class="h-72 bg-black/5 rounded-2xl animate-pulse" />
                <div class="h-72 bg-black/5 rounded-2xl animate-pulse" />
            </div>

            <div v-else class="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">
                <Card class="bg-white border border-black/10">
                    <CardHeader>
                        <CardTitle class="text-lg font-bold text-[#070607] flex items-center gap-2">
                            <User class="w-5 h-5 text-[#fc5000]" />
                            Informasi Pribadi
                        </CardTitle>
                        <CardDescription>Email: {{ profile?.email || auth.user?.email }}</CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <div class="flex items-center gap-4">
                            <img
                                v-if="profile?.avatar_url && !avatarBroken"
                                :src="profile.avatar_url"
                                :alt="profile.name"
                                class="w-16 h-16 rounded-full object-cover border border-black/10"
                                @error="avatarBroken = true"
                            />
                            <Avatar v-else class="w-16 h-16">
                                <AvatarFallback class="bg-[#fc5000] text-white font-bold text-xl">
                                    {{ (name || 'U').charAt(0).toUpperCase() }}
                                </AvatarFallback>
                            </Avatar>
                            <div class="space-y-1">
                                <p class="font-semibold text-sm text-[#070607]">{{ profile?.name }}</p>
                                <Button
                                    v-if="profile?.avatar_url"
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    :disabled="deletingAvatar"
                                    @click="handleDeleteAvatar"
                                    class="gap-1.5 text-red-700 border-red-200 hover:bg-red-50"
                                >
                                    <Trash2 class="w-3.5 h-3.5" />
                                    Hapus Foto
                                </Button>
                            </div>
                        </div>

                        <Alert v-if="profileMsg" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                            <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                            <AlertDescription>{{ profileMsg }}</AlertDescription>
                        </Alert>

                        <Alert v-if="profileErr" variant="destructive">
                            <AlertCircle class="w-4 h-4" />
                            <AlertDescription>{{ profileErr }}</AlertDescription>
                        </Alert>

                        <form @submit.prevent="handleUpdateProfile" class="space-y-4">
                            <div class="space-y-1.5">
                                <label for="prof-name" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Nama Lengkap
                                </label>
                                <Input id="prof-name" v-model="name" type="text" required />
                            </div>

                            <div class="space-y-1.5">
                                <label for="prof-phone" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Nomor Telepon / WhatsApp
                                </label>
                                <Input id="prof-phone" v-model="phone" type="tel" placeholder="08xxxxxxxxxx" />
                            </div>

                            <div class="space-y-1.5">
                                <label for="prof-avatar" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Ganti Foto Profil (Opsional, JPG/PNG)
                                </label>
                                <input
                                    :key="avatarKey"
                                    id="prof-avatar"
                                    type="file"
                                    accept=".jpg,.jpeg,.png"
                                    @change="(e) => { avatarFile = e.target.files?.[0] || null; }"
                                    class="block w-full text-sm text-black/70 file:mr-3 file:py-2 file:px-4 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-[#f7f6f2] file:text-[#070607] border border-black/15 rounded-lg p-1.5 bg-white"
                                />
                            </div>

                            <Button type="submit" :disabled="savingProfile" class="w-full min-h-[44px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white">
                                {{ savingProfile ? 'Menyimpan...' : 'Simpan Perubahan' }}
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card class="bg-white border border-black/10">
                    <CardHeader>
                        <CardTitle class="text-lg font-bold text-[#070607] flex items-center gap-2">
                            <Lock class="w-5 h-5 text-[#fc5000]" />
                            Ubah Kata Sandi
                        </CardTitle>
                        <CardDescription>
                            Mengubah kata sandi akan mengeluarkan sesi login pada perangkat lain.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <Alert v-if="passwordMsg" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                            <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                            <AlertDescription>{{ passwordMsg }}</AlertDescription>
                        </Alert>

                        <Alert v-if="passwordErr" variant="destructive">
                            <AlertCircle class="w-4 h-4" />
                            <AlertDescription>{{ passwordErr }}</AlertDescription>
                        </Alert>

                        <form @submit.prevent="handleChangePassword" class="space-y-4">
                            <div class="space-y-1.5">
                                <label for="curr-pw" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Kata Sandi Saat Ini
                                </label>
                                <Input id="curr-pw" v-model="currentPassword" type="password" required />
                            </div>

                            <div class="space-y-1.5">
                                <label for="new-pw" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Kata Sandi Baru (Min. 8 karakter)
                                </label>
                                <Input id="new-pw" v-model="newPassword" type="password" minlength="8" required />
                            </div>

                            <div class="space-y-1.5">
                                <label for="conf-pw" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Konfirmasi Kata Sandi Baru
                                </label>
                                <Input id="conf-pw" v-model="confirmPassword" type="password" minlength="8" required />
                            </div>

                            <Button type="submit" variant="outline" :disabled="savingPassword" class="w-full min-h-[44px] rounded-full border-black/20">
                                {{ savingPassword ? 'Memproses...' : 'Perbarui Kata Sandi' }}
                            </Button>
                        </form>
                    </CardContent>
                </Card>

                <Card v-if="isExpert" class="bg-white border border-black/10 lg:col-span-2">
                    <CardHeader>
                        <CardTitle class="text-lg font-bold text-[#070607] flex items-center gap-2">
                            <Briefcase class="w-5 h-5 text-[#fc5000]" />
                            Profil Profesional ({{ (profile?.role || auth.role) === 'lawyer' ? 'Advokat' : 'Paralegal' }})
                        </CardTitle>
                        <CardDescription>
                            Informasi ini tampil kepada klien saat Anda menangani kasus atau menerima eskalasi.
                        </CardDescription>
                    </CardHeader>
                    <CardContent class="space-y-4">
                        <Alert v-if="expertMsg" class="border-emerald-200 bg-emerald-50 text-emerald-900">
                            <CheckCircle2 class="w-4 h-4 text-emerald-600" />
                            <AlertDescription>{{ expertMsg }}</AlertDescription>
                        </Alert>

                        <Alert v-if="expertErr" variant="destructive">
                            <AlertCircle class="w-4 h-4" />
                            <AlertDescription>{{ expertErr }}</AlertDescription>
                        </Alert>

                        <form @submit.prevent="handleUpdateExpertProfile" class="space-y-4">
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                                <div class="space-y-1.5">
                                    <label for="exp-years" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                        Pengalaman (Tahun)
                                    </label>
                                    <Input id="exp-years" v-model.number="expertExperienceYears" type="number" min="0" max="60" />
                                </div>
                                <div class="space-y-1.5 sm:col-span-2">
                                    <label for="exp-tags" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                        Bidang Spesialisasi (pisahkan dengan koma, maks. 10)
                                    </label>
                                    <Input id="exp-tags" v-model="expertTagsInput" type="text" placeholder="Perdata, Perusahaan, Ketenagakerjaan" />
                                </div>
                            </div>

                            <div class="flex flex-wrap gap-2">
                                <button
                                    v-for="tag in presetTags"
                                    :key="tag"
                                    type="button"
                                    @click="togglePresetTag(tag)"
                                    class="text-xs px-3 py-1.5 rounded-full border transition-colors"
                                    :class="parseTags(expertTagsInput).some((t) => t.toLowerCase() === tag.toLowerCase())
                                        ? 'bg-[#fc5000] text-white border-[#fc5000]'
                                        : 'bg-[#f7f6f2] text-black/70 border-black/15 hover:border-[#fc5000]'"
                                >
                                    {{ tag }}
                                </button>
                            </div>

                            <div class="space-y-1.5">
                                <label for="exp-bio" class="text-xs font-semibold uppercase tracking-wider text-black/70">
                                    Bio Singkat &amp; Latar Belakang
                                </label>
                                <Textarea
                                    id="exp-bio"
                                    v-model="expertBio"
                                    rows="4"
                                    maxlength="2000"
                                    placeholder="Ceritakan pengalaman praktik, keahlian utama, dan pendekatan penanganan kasus Anda..."
                                />
                            </div>

                            <Button type="submit" :disabled="savingExpert" class="min-h-[44px] rounded-full bg-[#fc5000] hover:bg-[#e04700] text-white px-6">
                                {{ savingExpert ? 'Menyimpan...' : 'Simpan Profil Profesional' }}
                            </Button>
                        </form>
                    </CardContent>
                </Card>
            </div>
        </div>
    </div>
</template>
