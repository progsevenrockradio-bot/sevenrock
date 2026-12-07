<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StorePressSubmissionRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'submission_token' => ['required', 'string', 'max:1500'],
            'website' => ['nullable', 'string', 'max:0'],
            'contact_name' => ['required', 'string', 'max:150', 'not_regex:/[\r\n]/'],
            'email' => ['required', 'email:rfc', 'max:254', 'not_regex:/[\r\n]/'],
            'organization' => ['nullable', 'string', 'max:200'],
            'kind' => ['required', 'in:news,release,correction'],
            'artist' => ['required', 'string', 'max:200'],
            'title' => ['required', 'string', 'max:200'],
            'release_type' => ['nullable', 'in:single,ep,album,other'],
            'released_at' => ['nullable', 'date_format:Y-m-d'],
            'body' => ['required', 'string', 'min:80', 'max:30000'],
            'public_links' => ['nullable', 'string', 'max:5000'],
            'private_links' => ['nullable', 'string', 'max:5000'],
            'embargo' => ['nullable', 'string', 'max:500'],
            'original_publication' => ['required_if:kind,correction', 'nullable', 'url:http,https', 'max:2000'],
            'image_credit' => ['nullable', 'string', 'max:500'],
            'image_permission' => ['accepted'],
            'contact_consent' => ['accepted'],
            'attachments' => ['nullable', 'array', 'max:3'],
            'attachments.*' => ['file', 'max:8192', 'mimes:jpg,jpeg,png,webp,pdf', 'mimetypes:image/jpeg,image/png,image/webp,application/pdf'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'Completa este campo.', 'email.email' => 'Escribe un correo válido.',
            'body.min' => 'Incluye al menos 80 caracteres de información sobre la noticia.',
            'accepted' => 'Necesitamos tu confirmación para recibir y revisar el material.',
            'attachments.max' => 'Puedes adjuntar hasta tres archivos.',
            'attachments.*.max' => 'Cada archivo debe ocupar como máximo 8 MB.',
            'attachments.*.mimes' => 'Adjunta imágenes JPG, PNG, WebP o documentos PDF.',
            'original_publication.required_if' => 'Indica el enlace de la publicación que quieres corregir.',
        ];
    }
}
