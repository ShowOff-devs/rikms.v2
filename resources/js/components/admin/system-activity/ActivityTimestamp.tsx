const timestampFormat = new Intl.DateTimeFormat('en-US', {
    month: 'short',
    day: 'numeric',
    year: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
    second: '2-digit',
    hour12: true,
    timeZoneName: 'shortOffset',
});

export function ActivityTimestamp({ value }: { value: string | null }) {
    const date = value ? new Date(value) : null;

    if (!date || !Number.isFinite(date.getTime())) {
        return <span>Time unavailable</span>;
    }

    return (
        <time dateTime={date.toISOString()}>
            {timestampFormat.format(date)}
        </time>
    );
}
