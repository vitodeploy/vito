sudo rm -f {{ $dropIn }}.vito.bak {{ $dropIn }}.vito.bak.tmp

if sudo test -f {{ $dropIn }}; then
    sudo cp {{ $dropIn }} {{ $dropIn }}.vito.bak.tmp
    sudo mv {{ $dropIn }}.vito.bak.tmp {{ $dropIn }}.vito.bak
else
    sudo install -m 644 /dev/null {{ $dropIn }}.vito.bak
fi

sudo install -m 600 -o clickhouse -g clickhouse /dev/null {{ $dropIn }}

sudo tee {{ $dropIn }} > /dev/null <<'EOXML'
<clickhouse>
@if ($open)
    <listen_host replace="replace">0.0.0.0</listen_host>
    <http_port remove="remove"/>
    <protocols>
        <vito_http>
            <type>http</type>
            <host>127.0.0.1</host>
            <port>8123</port>
            <description>http</description>
        </vito_http>
    </protocols>
@else
    <listen_host replace="replace">127.0.0.1</listen_host>
@endif
</clickhouse>
EOXML
