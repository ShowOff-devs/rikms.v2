import { Upload } from 'lucide-react';
import { useRef } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';

type FileUploaderProps = {
    fileName?: string;
    helperText: string;
    accept: string;
    error?: string;
    validationField?: string;
    errorId?: string;
    disabled?: boolean;
    buttonLabel?: string;
    showPicker?: boolean;
    onFileSelect: (file: File) => void;
};

export default function FileUploader({
    fileName,
    helperText,
    accept,
    error,
    validationField,
    errorId,
    disabled = false,
    buttonLabel = 'Browse File',
    showPicker = true,
    onFileSelect,
}: FileUploaderProps) {
    const inputRef = useRef<HTMLInputElement>(null);

    const handleFiles = (files: FileList | null) => {
        const file = files?.item(0);

        if (file && !disabled && showPicker) {
            onFileSelect(file);
        }
    };

    return (
        <div
            data-validation-field={validationField}
            tabIndex={validationField ? -1 : undefined}
            aria-invalid={error ? true : undefined}
            aria-describedby={error ? errorId : undefined}
            className={cn(
                'flex min-h-[250px] flex-col items-center justify-center rounded-[14px] border border-dashed bg-white px-6 py-8 text-center',
                error ? 'border-[#fb2c36] bg-[#fff7f7]' : 'border-[#d1d5dc]',
            )}
            onDragOver={(event) => event.preventDefault()}
            onDrop={(event) => {
                event.preventDefault();
                handleFiles(event.dataTransfer.files);
            }}
        >
            <input
                ref={inputRef}
                type="file"
                className="hidden"
                accept={accept}
                disabled={disabled}
                onChange={(event) => {
                    handleFiles(event.currentTarget.files);
                    event.currentTarget.value = '';
                }}
            />
            <div className="flex size-14 items-center justify-center rounded-[14px] bg-[#e5e7eb] text-[#1e3a8a]">
                <Upload className="size-7" />
            </div>
            <p className="mt-4 text-sm font-semibold text-[#344054]">
                {fileName ?? 'Drag & drop your document here'}
            </p>
            {showPicker && <p className="mt-1 text-xs text-[#99a1af]">or</p>}
            {showPicker && (
                <Button
                    type="button"
                    disabled={disabled}
                    className="mt-4 h-10 rounded-[14px] bg-[#1e3a8a] px-5 text-white hover:bg-[#172f70]"
                    onClick={() => inputRef.current?.click()}
                >
                    <Upload className="size-4" />
                    {buttonLabel}
                </Button>
            )}
            <p className="mt-5 text-xs text-[#99a1af]">{helperText}</p>
            {error ? (
                <p
                    id={errorId}
                    role="alert"
                    className="mt-3 text-xs font-medium text-[#b91c1c]"
                >
                    {error}
                </p>
            ) : null}
        </div>
    );
}
