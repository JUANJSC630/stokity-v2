export default function HeadingSmall({ title, description }: { title: string; description?: string }) {
    return (
        <header>
            <h2 className="mb-0.5 text-base font-medium">{title}</h2>
            {description && <p className="text-sm text-muted-foreground">{description}</p>}
        </header>
    );
}
