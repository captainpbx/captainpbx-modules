export function SoonBadge({ label }: { label: string }) {
  return <span className="portal-soon">{label}</span>;
}

export function SoonPanel({
  title,
  body,
}: {
  title: string;
  body: string;
}) {
  return (
    <div className="portal-soon-panel">
      <strong>{title}</strong>
      <p>{body}</p>
    </div>
  );
}
