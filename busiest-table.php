<table class="cc-period-table" aria-label="Busiest periods by entries">
  <thead><tr><th scope="col">Period</th><th scope="col">Dates</th><th scope="col">Entries</th><th scope="col">Exits</th></tr></thead>
  <tbody>
  <?php foreach ($leaders as $kind => $row): ?>
    <tr><th scope="row"><?= htmlspecialchars($kind) ?></th>
    <?php if ($row):
        $start = new DateTimeImmutable($row['period_start']);
        $end = $kind === 'Week' ? $start->modify('+6 days') : ($kind === 'Month' ? $start->modify('last day of this month') : $start);
        $label = $kind === 'Month' ? $start->format('F Y') : $start->format('M j, Y');
        if ($kind === 'Week') $label .= ' – ' . $end->format('M j, Y');
        $scale = max(1, (int)$row['arrivals'], (int)$row['departures']);
    ?>
      <td><a href="records.php?from=<?= $start->format('Y-m-d') ?>&amp;to=<?= $end->format('Y-m-d') ?>"><?= $label ?></a></td>
      <?php foreach (['arrivals','departures'] as $series): ?>
        <td class="cc-period-count"><?= number_format((int)$row[$series]) ?><span aria-hidden="true"><i style="width:<?= 100 * (int)$row[$series] / $scale ?>%"></i></span></td>
      <?php endforeach; ?>
    <?php else: ?>
      <td colspan="3">Waiting for an entry</td>
    <?php endif; ?></tr>
  <?php endforeach; ?>
  </tbody>
</table>
