@php($l = $language)
<!DOCTYPE html>
<html>
<body style="font-family: Arial, sans-serif; color: #222;">
    <p>{{ __('investor.mail_hello', ['name' => $investor->name], $l) }}</p>
    <p>{{ __('investor.mail_intro', ['period' => $periodLabel], $l) }}</p>

    <table cellpadding="6" cellspacing="0" border="1" style="border-collapse: collapse; border-color: #ccc; font-size: 14px;">
        <thead style="background: #f3f3f3;">
            <tr>
                <th align="left">{{ __('investor.building', [], $l) }}</th>
                <th align="right">{{ __('investor.share', [], $l) }}</th>
                <th align="right">{{ __('investor.income', [], $l) }}</th>
                <th align="right">{{ __('investor.expense', [], $l) }}</th>
                <th align="right">{{ __('investor.net', [], $l) }}</th>
                <th align="right">{{ __('investor.my_net', [], $l) }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($statement['buildings'] as $b)
                <tr>
                    <td>{{ $b['name'] }}</td>
                    <td align="right">{{ $b['share'] }}%</td>
                    <td align="right">{{ $b['income'] }}</td>
                    <td align="right">{{ $b['expense'] }}</td>
                    <td align="right">{{ $b['net'] }}</td>
                    <td align="right"><strong>{{ $b['my_net'] }}</strong></td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2"><strong>{{ __('investor.total', [], $l) }}</strong></td>
                <td align="right">{{ $statement['totals']['income'] }}</td>
                <td align="right">{{ $statement['totals']['expense'] }}</td>
                <td align="right">{{ $statement['totals']['net'] }}</td>
                <td align="right"><strong>{{ $statement['totals']['my_net'] }}</strong></td>
            </tr>
        </tfoot>
    </table>

    <p style="font-size: 12px; color: #666;">{{ __('investor.mail_note', [], $l) }}</p>
    @if ($link)
        <p><a href="{{ $link }}">{{ __('investor.mail_link', [], $l) }}</a></p>
    @endif
</body>
</html>