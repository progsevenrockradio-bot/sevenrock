@php
    $isEdit = $video->exists;
    $admin = $themeAppearance['admin_texts'];
    $initialFocalMode = old('image_focal_mode', $video->image_focal_mode ?: 'auto') === 'manual' ? 'manual' : 'auto';
    $initialFocalX = (int) old('image_focal_x', $video->image_focal_x ?? 50);
    $initialFocalY = (int) old('image_focal_y', $video->image_focal_y ?? 10);
    $initialPreviewUrl = $video->exists ? ($video->resolvedThumbnailUrl() ?? '') : '';
@endphp

<div
    class="grid gap-5 md:grid-cols-2"
    x-data="{
        focalMode: @js($initialFocalMode),
        focalX: {{ $initialFocalX }},
        focalY: {{ $initialFocalY }},
        previewUrl: @js($initialPreviewUrl),
        ytUrl: @js(old('youtube_url', $video->youtube_url ?? '')),
        imageInput: @js(old('image', $video->image ?? '')),
        extractYtThumb(url) {
            const m = String(url || '').match(/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?|shorts|live)\/|.*[?&]v=)|youtu\.be\/)([^&?\s]{11})/i);
            return m && m[1] ? 'https://i.ytimg.com/vi/' + m[1] + '/hqdefault.jpg' : '';
        },
        updatePreviewFromInputs() {
            const manual = String(this.imageInput || '').trim();
            if (manual !== '') {
                this.previewUrl = manual;
            } else {
                this.previewUrl = this.extractYtThumb(this.ytUrl);
            }
        },
        handleFileChange(e) {
            const file = e.target.files && e.target.files[0];
            if (file) {
                this.previewUrl = URL.createObjectURL(file);
                this.resetAuto();
            }
        },
        resetAuto() {
            this.focalMode = 'auto';
            this.focalX = 50;
            this.focalY = 10;
        },
        objectPosition() {
            return this.focalMode === 'manual' ? `${this.focalX}% ${this.focalY}%` : '50% 10%';
        }
    }"
>
    <div>
        <label class="block text-xs font-medium uppercase tracking-wider text-gray-300 mb-1.5">Título del vídeo <span class="text-[#c32720]">*</span></label>
        <input name="title" id="title-input" value="{{ old('title', $video->title) }}" class="w-full rounded-lg border border-white/10 bg-black/40 px-3.5 py-2 text-sm text-gray-100 focus:border-[#c32720] focus:outline-none" required placeholder="Ej. Iron Maiden - The Trooper (Live)">
    </div>

    <div>
        <label class="block text-xs font-medium uppercase tracking-wider text-gray-300 mb-1.5">Slug (Enlace permanente)</label>
        <input name="slug" id="slug-input" value="{{ old('slug', $video->slug) }}" class="w-full rounded-lg border border-white/10 bg-black/40 px-3.5 py-2 text-xs font-mono text-gray-300 placeholder-gray-600 focus:border-[#c32720] focus:outline-none" placeholder="the-trooper-live">
    </div>

    <div class="md:col-span-2">
        <label class="block text-xs font-medium uppercase tracking-wider text-gray-300 mb-1.5">URL del vídeo en YouTube <span class="text-[#c32720]">*</span></label>
        <input name="youtube_url" x-model="ytUrl" @input="updatePreviewFromInputs()" value="{{ old('youtube_url', $video->youtube_url) }}" class="w-full rounded-lg border border-white/10 bg-black/40 px-3.5 py-2 text-sm text-gray-100 focus:border-[#c32720] focus:outline-none" required placeholder="https://www.youtube.com/watch?v=...">
    </div>

    <div class="md:col-span-2">
        <label class="block text-xs font-medium uppercase tracking-wider text-gray-300 mb-1.5">Ruta o URL de miniatura personalizada (Opcional)</label>
        <input name="image" x-model="imageInput" @input="updatePreviewFromInputs(); resetAuto()" value="{{ old('image', $video->image) }}" class="w-full rounded-lg border border-white/10 bg-black/40 px-3.5 py-2 text-sm text-gray-100 focus:border-[#c32720] focus:outline-none" placeholder="https://... o ruta relativa">
    </div>

    <div class="md:col-span-2">
        <label class="block text-xs font-medium uppercase tracking-wider text-gray-300 mb-1.5">Subir archivo de miniatura</label>
        <input type="file" name="image_file" @change="handleFileChange($event)" class="block w-full text-xs text-gray-400 file:mr-3 file:py-1.5 file:px-3 file:rounded-md file:border-0 file:text-xs file:font-medium file:bg-white/10 file:text-gray-200 hover:file:bg-white/20">
    </div>

    {{-- Encuadre de la miniatura en tarjetas 16:9 (opcional; automático por defecto) --}}
    <div class="md:col-span-2 rounded-xl border border-white/10 bg-black/25 p-4 space-y-4">
        <div class="flex items-center justify-between gap-2">
            <label for="video_image_focal_mode" class="block text-xs font-medium uppercase tracking-wider text-gray-300">Encuadre de miniatura (16:9)</label>
            <span class="text-[11px] text-gray-400">Opcional</span>
        </div>

        <div class="grid gap-4 md:grid-cols-2 items-start">
            <div class="space-y-3">
                <select
                    id="video_image_focal_mode"
                    name="image_focal_mode"
                    x-model="focalMode"
                    class="w-full rounded-lg border border-white/10 bg-black/40 px-3 py-2 text-xs text-gray-100 focus:border-[#c32720] focus:outline-none"
                >
                    <option value="auto">Automático (recomendado)</option>
                    <option value="manual">Ajuste manual</option>
                </select>

                <div x-show="focalMode === 'manual'" x-cloak class="space-y-3 rounded-lg border border-white/10 bg-black/30 p-3">
                    <div>
                        <div class="flex items-center justify-between text-[11px] text-gray-300 mb-1">
                            <label for="video_image_focal_x">Desplazamiento horizontal</label>
                            <span x-text="`${focalX}%`"></span>
                        </div>
                        <input
                            id="video_image_focal_x"
                            type="range"
                            min="0"
                            max="100"
                            step="1"
                            name="image_focal_x"
                            x-model.number="focalX"
                            :disabled="focalMode !== 'manual'"
                            class="lucille-range-slider w-full"
                        >
                    </div>
                    <div>
                        <div class="flex items-center justify-between text-[11px] text-gray-300 mb-1">
                            <label for="video_image_focal_y">Desplazamiento vertical</label>
                            <span x-text="`${focalY}%`"></span>
                        </div>
                        <input
                            id="video_image_focal_y"
                            type="range"
                            min="0"
                            max="100"
                            step="1"
                            name="image_focal_y"
                            x-model.number="focalY"
                            :disabled="focalMode !== 'manual'"
                            class="lucille-range-slider w-full"
                        >
                    </div>
                    <button
                        type="button"
                        @click="resetAuto()"
                        class="inline-flex items-center rounded border border-white/15 bg-white/5 px-2.5 py-1 text-[11px] font-medium text-gray-200 hover:bg-white/10 focus:outline-none focus:ring-2 focus:ring-[#c32720]"
                    >
                        Restablecer encuadre automático
                    </button>
                </div>

                <p class="text-[11px] text-gray-400">
                    Por defecto prioriza la zona superior para evitar cortes de cabezas sin alterar el archivo original. Si sustituyes la miniatura, vuelve automáticamente a Automático.
                </p>
            </div>

            <div>
                <div class="text-[11px] uppercase tracking-wider text-gray-400 mb-1.5">Vista previa en portada (16:9)</div>
                <div class="relative aspect-video w-full overflow-hidden rounded-lg border border-white/10 bg-[#0e0e11]">
                    <template x-if="previewUrl">
                        <img :src="previewUrl" alt="Vista previa de miniatura" class="h-full w-full object-cover" :style="`object-position: ${objectPosition()};`">
                    </template>
                    <template x-if="!previewUrl">
                        <div class="flex h-full w-full items-center justify-center text-xs text-gray-500">Sin miniatura para previsualizar</div>
                    </template>
                </div>
            </div>
        </div>
    </div>

    <div class="md:col-span-2">
        <label class="block text-xs font-medium uppercase tracking-wider text-gray-300 mb-1.5">Descripción o sinopsis del vídeo</label>
        <textarea name="summary" rows="4" class="w-full rounded-lg border border-white/10 bg-black/40 px-3.5 py-2 text-sm text-gray-100 focus:border-[#c32720] focus:outline-none" placeholder="Detalles de la actuación o créditos del videoclip...">{{ old('summary', $video->summary) }}</textarea>
    </div>

    <div class="md:col-span-2 flex items-center gap-3 pt-1">
        <input type="hidden" name="is_featured" value="0">
        <input type="checkbox" name="is_featured" id="is_featured" value="1" @checked(old('is_featured', $video->is_featured)) class="h-4 w-4 rounded border-white/20 bg-black/40 text-[#c32720] focus:ring-[#c32720]">
        <label for="is_featured" class="text-sm font-medium text-gray-200 cursor-pointer">Vídeo Destacado (Mostrar en portada principal)</label>
    </div>
</div>

<div class="mt-6 pt-5 border-t border-white/10 flex flex-wrap gap-3">
    <button type="submit" class="inline-flex items-center justify-center gap-2 h-10 px-5 rounded-lg bg-[#c32720] hover:bg-[#a8201a] text-white text-xs font-semibold tracking-wide shadow-md shadow-red-950/40 transition-all">
        {{ $isEdit ? 'Guardar Vídeo' : 'Crear Vídeo' }}
    </button>
    <a href="{{ route('admin.videos.index') }}" class="inline-flex items-center justify-center gap-2 h-10 px-4 rounded-lg border border-white/10 bg-white/5 hover:bg-white/10 text-gray-200 text-xs font-medium transition-all">
        Volver a Vídeos
    </a>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        const titleInput = document.getElementById('title-input');
        const slugInput = document.getElementById('slug-input');

        if (titleInput && slugInput) {
            titleInput.addEventListener('input', function () {
                let slug = titleInput.value.toString().toLowerCase()
                    .trim()
                    .replace(/\s+/g, '-')
                    .replace(/[^\w\-]+/g, '')
                    .replace(/\-\-+/g, '-')
                    .replace(/^-+/, '')
                    .replace(/-+$/, '');
                slugInput.value = slug;
            });
        }
    });
</script>
