<!doctype html>
<meta charset="utf-8">
<title>Profiles</title>
<form><input name="q" value="{{ $term }}" placeholder="username or name"> <button>Search</button></form>
<table border="1" cellpadding="4">
    <tr><th>username</th><th>name</th><th>likes</th><th>last success</th><th>last failure</th></tr>
    @foreach ($profiles as $profile)
        <tr>
            <td>{{ $profile->username }}</td>
            <td>{{ $profile->name }}</td>
            <td>{{ $profile->likes }}</td>
            <td>{{ $profile->last_succeeded_at }}</td>
            <td>{{ $profile->last_failed_at }} {{ $profile->last_failure_kind }}</td>
        </tr>
    @endforeach
</table>
