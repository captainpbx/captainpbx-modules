type Item = {
  id: string;
  kind: string;
  natural_key: string;
  status: string;
};

export function PreviewTable({ items, kindLabel }: { items: Item[]; kindLabel: (kind: string) => string }) {
  if (items.length === 0) {
    return <p className="captainimport-preview-empty">{kindLabel('empty')}</p>;
  }

  return (
    <table className="captainimport-preview">
      <thead>
        <tr>
          <th>Kind</th>
          <th>Key</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        {items.map((item) => (
          <tr key={item.id}>
            <td>{kindLabel(item.kind)}</td>
            <td>{item.natural_key}</td>
            <td>{item.status}</td>
          </tr>
        ))}
      </tbody>
    </table>
  );
}
